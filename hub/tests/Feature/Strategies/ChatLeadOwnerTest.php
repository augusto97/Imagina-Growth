<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Strategies\Support\StrategyResults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * Estrategias en un negocio de servicios (0.84.0, auditoría 84 M4): un cliente ganado por un chat solo contaba para
 * «Responde al instante a cada contacto»; con esa apagada, la pantalla decía $0 aunque el agente y la bandeja estuvieran
 * prendidos y el Inicio mostrara $8.790.000. Ahora cuenta para quien atendió ese chat, y lo que no es de ninguna
 * estrategia se dice.
 */

beforeEach(function () {
    FakeAiGateway::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:30', 'America/Bogota'));
    $this->strategyWorld(site: false, channels: ['whatsapp']);
    $this->ws->forceFill(['vertical' => 'health'])->save();
    $this->from = CarbonImmutable::parse('2026-11-01', 'America/Bogota');
    $this->to = CarbonImmutable::parse('2026-11-20 10:30', 'America/Bogota');
});

/** Un cliente ganado; con `$turn`, la IA atendió su chat en esa fecha. */
function chatLead($test, string $origin, int $value, string $wonAt, ?string $turn = null, string $status = 'replied'): string
{
    $contact = strtoupper((string) Str::ulid());
    $won = CarbonImmutable::parse($wonAt, 'America/Bogota')->utc();
    DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact, 'origin' => $origin, 'stage' => 'won',
        'won_at' => $won, 'value_ws' => $value, 'created_at' => $won->subDays(3), 'updated_at' => $won]);
    if ($turn !== null) {
        $chat = strtoupper((string) Str::ulid());
        DB::table('conversations')->insert(['id' => $chat, 'workspace_id' => $test->ws->id, 'contact_id' => $contact, 'channel_account_id' => $test->channelId ?? strtoupper((string) Str::ulid()),
            'status' => 'open', 'created_at' => $won->subDays(3), 'updated_at' => $won]);
        $at = CarbonImmutable::parse($turn, 'America/Bogota')->utc();
        DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $chat, 'mode' => 'auto', 'is_test' => false,
            'status' => $status, 'created_at' => $at, 'updated_at' => $at]);
    }

    return $contact;
}

/** @return array<string, string> estrategia (o el módulo sin estrategia) → dinero */
function leadOwners($test, array $on): array
{
    $results = app(StrategyResults::class)->forPeriod($test->ws, $test->from, $test->to, $on);
    $total = app(MoneyGenerated::class)->forWorkspace($test->ws, $test->from, $test->to)['total'];
    // El reparto siempre suma lo generado: una venta nunca se pierde ni cuenta dos veces.
    expect(collect($results['breakdown'])->sum(fn ($r) => (float) $r['revenue']))->toEqual((float) $total);

    return collect($results['breakdown'])->mapWithKeys(fn ($r) => [$r['strategy'] ?? 'sin:'.$r['bucket'] => $r['revenue']])->sortKeys()->all();
}

it('un cliente ganado por un chat cuenta para quien lo atendió cuando «Responde al instante» está apagada', function () {
    chatLead($this, 'whatsapp', 8790000, '2026-11-12 09:00', turn: '2026-11-10 21:00');     // lo atendió la IA
    chatLead($this, 'instagram', 500000, '2026-11-13 09:00');                                // lo atendió el equipo
    chatLead($this, 'whatsapp', 40000, '2026-11-14 09:00', turn: '2026-11-15 08:00');        // la IA llegó después de ganarlo
    chatLead($this, 'whatsapp', 3000, '2026-11-14 10:00', turn: '2026-11-13 08:00', status: 'blocked'); // la IA no llegó a atenderlo
    chatLead($this, 'form', 700000, '2026-11-15 09:00');                                     // no salió de un chat
    $always = [[null, null]];

    expect(leadOwners($this, ['ai_sales_agent' => $always, 'inbox_assignment' => $always]))
        ->toBe(['ai_sales_agent' => '8790000.00', 'inbox_assignment' => '543000.00', 'sin:leads' => '700000.00'])
        // Con el agente apagado y la bandeja encendida, el chat es de la bandeja.
        ->and(leadOwners($this, ['inbox_assignment' => $always]))->toBe(['inbox_assignment' => '9333000.00', 'sin:leads' => '700000.00'])
        // Encendida, «Responde al instante» sigue siendo la dueña de todos.
        ->and(leadOwners($this, ['service_lead' => $always, 'ai_sales_agent' => $always, 'inbox_assignment' => $always]))->toBe(['service_lead' => '10033000.00'])
        // Sin ninguna encendida, nadie se lo apunta.
        ->and(leadOwners($this, []))->toBe(['sin:leads' => '10033000.00']);

    // Solo mientras estuvo encendida: el agente se prendió después de ganar ese cliente.
    $late = [[CarbonImmutable::parse('2026-11-16', 'America/Bogota'), null]];
    expect(leadOwners($this, ['ai_sales_agent' => $late]))->toBe(['sin:leads' => '10033000.00']);
});

it('la lista de ventas de la estrategia es la de su cifra', function () {
    $contact = chatLead($this, 'whatsapp', 8790000, '2026-11-12 09:00', turn: '2026-11-10 21:00');
    chatLead($this, 'instagram', 500000, '2026-11-13 09:00');
    $on = ['ai_sales_agent' => [[null, null]], 'inbox_assignment' => [[null, null]]];
    $sales = app(StrategyResults::class)->salesOf($this->ws, 'ai_sales_agent', $this->from, $this->to, $on);

    expect($sales['total'])->toBe(1)->and($sales['rows'][0])->toMatchArray(['contact_id' => $contact, 'amount' => '8790000.00'])
        ->and(app(StrategyResults::class)->salesOf($this->ws, 'inbox_assignment', $this->from, $this->to, $on)['total'])->toBe(1);
});

it('Estrategias dice lo que se generó sin una estrategia: con lo de las estrategias suma lo del Inicio', function () {
    chatLead($this, 'form', 8790000, '2026-11-12 09:00');
    $catalog = $this->actingAs($this->owner)->getJson($this->strategies())->assertOk()->json();
    $home = $this->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('money.total');

    expect($catalog['others'])->toBe([['bucket' => 'leads', 'name' => 'Contactos ganados', 'revenue' => '8790000.00', 'orders' => 1]])
        ->and(collect($catalog['data'])->sum(fn ($s) => (float) ($s['result']['revenue'] ?? 0)) + collect($catalog['others'])->sum(fn ($o) => (float) $o['revenue']))->toEqual((float) $home);
});
