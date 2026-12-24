<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentToday;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * El estudio del agente más claro (0.32.0, revisión de módulos C5): «Lo de hoy» arriba (atendiendo, esperando y vendido
 * hoy, con las reglas de siempre: `AgentPerformance::conversations`, `WaitingChats::waiting` por el número de la
 * bandeja y `MoneyGenerated::aiSales`), el texto de venta solo la primera vez y cada cifra del resumen frente al periodo
 * anterior (`previous`).
 */

beforeEach(function () {
    FakeAiGateway::install();
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->wa = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
    $this->api = "/api/w/{$this->ws->publicId()}/agent";
});

function todayAgent($test, bool $on = true, array $extra = []): void
{
    $test->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $test->ws->id, 'enabled' => $on, 'default_mode' => $on ? 'auto' : 'off', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]] + $extra));
}

function todayChat($test, array $cols = [], ?string $relationship = null): string
{
    $contact = $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Ana', 'phone' => '+57300'.random_int(1000000, 9999999)]));
    if ($relationship !== null) {
        DB::table('contacts')->where('id', $contact->id)->update(['relationship' => $relationship]);
    }
    $id = strtoupper((string) Str::ulid());
    DB::table('conversations')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa,
        'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => now()->subHour(), 'created_at' => now()->subHour(), 'updated_at' => now()]);

    return $id;
}

function todayTurn($test, string $conversation, string $status, CarbonImmutable $at, array $cols = []): void
{
    DB::table('ai_agent_turns')->insert($cols + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $conversation,
        'mode' => 'auto', 'status' => $status, 'is_test' => false, 'created_at' => $at->utc(), 'updated_at' => $at->utc()]);
}

/** Un pedido pagado en `$at` cuyo carrito armó la IA en ese chat (la regla de `MoneyGenerated::aiSales`). */
function todayAiSale($test, string $conversation, int $amount, CarbonImmutable $at): void
{
    $order = strtoupper((string) Str::ulid());
    DB::table('orders')->insert(['id' => $order, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => $at->utc(), 'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount,
        'created_at' => $at->utc(), 'updated_at' => $at->utc()]);
    $cart = strtoupper((string) Str::ulid());
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'token' => Str::random(20), 'status' => 'converted',
        'order_id' => $order, 'last_activity_at' => $at->utc(), 'created_at' => $at->utc(), 'updated_at' => $at->utc()]);
    todayTurn($test, $conversation, 'replied', $at, ['cart_id' => $cart]);
}

it('«Lo de hoy»: los chats que atendió la IA hoy, los que esperan a una persona y lo que vendió hoy, con las reglas de siempre', function () {
    todayAgent($this, true, ['profile' => ['about' => 'Pinturas en Manizales']]);
    $ana = todayChat($this);
    $beto = todayChat($this, ['ai_hold' => 'handoff']);
    todayChat($this, ['ai_hold' => 'review']);
    todayChat($this, ['ai_hold' => 'handoff', 'status' => 'pending']);           // «en espera»: no espera a nadie
    todayChat($this, ['ai_hold' => 'handoff'], 'personal');                      // personal: va en «Personales»
    $now = CarbonImmutable::now('America/Bogota');
    todayTurn($this, $beto, 'handoff', $now->subHours(2));
    todayAiSale($this, $ana, 120000, $now->subHour());
    todayAiSale($this, $ana, 50000, $now->subDay());                             // ayer: no es de hoy
    $old = todayChat($this);
    todayTurn($this, $old, 'replied', $now->subDays(2));                         // atendido antes de hoy

    $today = $this->actingAs($this->owner)->getJson("{$this->api}/today")->assertOk()->json();

    expect($today['attending'])->toBe(2)
        ->and($today['waiting'])->toBe(2)
        ->and($today['sold'])->toBe(['revenue' => '120000.00', 'orders' => 1, 'currency' => 'COP'])
        ->and($today['first_time'])->toBeFalse()
        ->and($today['since'])->toStartWith('2026-12-11T00:00:00');

    // Las mismas cifras de la bandeja («Por atender») y de lo que vendió la IA en el Inicio y el estudio.
    $badge = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/badge")->assertOk()->json('waiting');
    expect($today['waiting'])->toBe($badge);
    $ai = $this->inWs(fn () => app(MoneyGenerated::class)->aiSales($this->ws, $now->startOfDay(), $now->addSecond()));
    expect($today['sold']['revenue'])->toBe($ai['revenue'])->and($today['sold']['orders'])->toBe($ai['orders']);
});

it('el texto de venta sale solo la primera vez: mientras el agente nunca se ha prendido o no sabe nada del negocio', function () {
    // Sin ajustes ni turnos: nunca se ha prendido.
    expect($this->actingAs($this->owner)->getJson("{$this->api}/today")->assertOk()->json('first_time'))->toBeTrue();

    // Prendido pero sin ficha ni biblioteca: todavía no sabe nada.
    todayAgent($this);
    expect($this->inWs(fn () => AgentToday::firstTime($this->ws->id)))->toBeTrue();

    // Con algo en la biblioteca ya no es la primera vez.
    $this->inWs(fn () => KnowledgeSource::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'faq', 'title' => 'Envíos', 'status' => 'ready',
        'question' => '¿Hacen envíos?', 'body' => 'Sí, a todo el país.']));
    expect($this->inWs(fn () => AgentToday::firstTime($this->ws->id)))->toBeFalse();

    // Apagado otra vez, pero ya atendió chats de verdad: se prendió alguna vez.
    DB::table('ai_agent_settings')->where('workspace_id', $this->ws->id)->update(['enabled' => false, 'default_mode' => 'off']);
    todayTurn($this, todayChat($this), 'replied', CarbonImmutable::now()->subDays(3));
    expect($this->inWs(fn () => AgentToday::firstTime($this->ws->id)))->toBeFalse();
});

it('quien no ve todos los chats solo cuenta los que esperan y puede abrir en la bandeja', function () {
    todayAgent($this);
    $agent = $this->userWith2fa();
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    todayChat($this, ['ai_hold' => 'handoff', 'assignee_id' => $agent->id]);
    todayChat($this, ['ai_hold' => 'handoff', 'assignee_id' => $this->owner->id]);

    expect($this->actingAs($this->owner)->getJson("{$this->api}/today")->assertOk()->json('waiting'))->toBe(2);
    $mine = $this->actingAs($agent)->getJson("{$this->api}/today")->assertOk()->json('waiting');
    expect($mine)->toBe($this->actingAs($agent)->getJson("/api/w/{$this->ws->publicId()}/inbox/badge")->assertOk()->json('waiting'))
        ->and($mine)->toBeLessThan(2);
});

it('cada cifra del resumen trae el periodo anterior del mismo largo, con las mismas reglas', function () {
    todayAgent($this);
    $now = CarbonImmutable::now('America/Bogota');
    $ana = todayChat($this);
    $beto = todayChat($this);
    $caro = todayChat($this);
    // Este periodo (7 días): dos chats, uno pasado a una persona, y una venta.
    todayTurn($this, $ana, 'replied', $now->subDays(2));
    todayTurn($this, $beto, 'handoff', $now->subDays(3));
    todayAiSale($this, $ana, 80000, $now->subDays(2));
    // El periodo anterior (de 14 a 7 días atrás): un chat resuelto solo y una venta.
    todayTurn($this, $caro, 'replied', $now->subDays(10));
    todayAiSale($this, $caro, 30000, $now->subDays(10));
    // Más atrás: no cuenta en ninguno de los dos.
    todayTurn($this, todayChat($this), 'replied', $now->subDays(20));

    $perf = $this->actingAs($this->owner)->getJson("{$this->api}/performance?days=7")->assertOk()->json();

    expect($perf['conversations'])->toBe(2)
        ->and($perf['previous']['conversations'])->toBe(1)   // el chat de Caro, con su venta
        ->and($perf['previous']['handoffs'])->toBe(0)
        ->and($perf['previous']['sales'])->toBe(['orders' => 1, 'revenue' => '30000.00'])
        ->and($perf['previous']['resolved_rate'])->toEqual(1);
    $from = CarbonImmutable::instance(now()->subDays(7)->startOfDay());
    $ai = $this->inWs(fn () => app(MoneyGenerated::class)->aiSales($this->ws, $from->subDays(7), $from));
    expect($perf['previous']['sales']['revenue'])->toBe($ai['revenue']);
});

it('las cifras de los chats de la IA salen contadas en SQL con lo mismo que la lista de chats (rendimiento)', function () {
    $now = CarbonImmutable::now('America/Bogota');
    $other = strtoupper((string) Str::ulid());
    $handoff = fn (string $chat, CarbonImmutable $at, array $data = []) => DB::table('conversation_events')->insert(['workspace_id' => $this->ws->id,
        'conversation_id' => $chat, 'kind' => 'handoff', 'actor' => 'ai', 'data' => json_encode($data + ['reason' => 'needs_person']), 'created_at' => $at->utc()]);
    [$a, $b, $c, $d, $e, $f, $g, $h] = array_map(fn () => todayChat($this), range(1, 8));
    todayTurn($this, $a, 'replied', $now->subHours(3));
    todayTurn($this, $a, 'replied', $now->subHours(2));                          // el mismo chat dos veces
    todayTurn($this, $b, 'handoff', $now->subHours(2));
    todayTurn($this, $c, 'replied', $now->subHours(2));
    $handoff($c, $now->subHour());                                               // pasó por un evento del principal
    todayTurn($this, $d, 'replied', $now->subHours(2), ['ai_agent_id' => $other]);
    todayTurn($this, $e, 'suggested', $now->subHours(2), ['ai_agent_id' => $other]);
    $handoff($e, $now->subHour(), ['agent' => 'agt_otro']);
    $handoff($f, $now->subHour());                                               // traspaso sin turno atendido
    todayTurn($this, $g, 'replied', $now->subHours(2), ['is_test' => true]);     // prueba: no cuenta
    todayTurn($this, $h, 'replied', $now->subDays(3));                           // fuera del periodo
    todayTurn($this, $h, 'failed', $now->subHour());                             // no atendido

    $perf = app(AgentPerformance::class);
    $cases = [
        [$now->subDay(), null, null, false],
        [$now->subDay(), $now->subMinutes(90), null, false],
        [$now->subWeek(), null, null, false],
        [$now->subDay(), null, 'main', null],
        [$now->subDay(), null, 'agt_otro', $other],
        [$now->subDay(), null, null, $other],
    ];
    $this->inWs(function () use ($perf, $cases) {
        foreach ($cases as [$from, $to, $agent, $agentId]) {
            $lists = $perf->conversations($from, $to, $agent, $agentId);
            expect($perf->counts($from, $to, $agent, $agentId))->toBe(['attended' => count($lists['attended']), 'handed' => count($lists['handed']),
                'alone' => count($lists['alone']), 'cases' => count($lists['cases']), 'replies' => $lists['replies']]);
        }
        expect($perf->counts(CarbonImmutable::now()->subDay()))->toBe(['attended' => 5, 'handed' => 4, 'alone' => 2, 'cases' => 0, 'replies' => 4]);
    });
});
