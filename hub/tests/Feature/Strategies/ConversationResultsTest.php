<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * «Ventas desde conversaciones» arriba de Resultados (0.29.0, R1): el total del periodo partido en IA y equipo, el
 * embudo chats → con respuesta → con enlace o carrito → venta, la nota promedio de los chats y, sin chats, qué hacer.
 * Una sola cifra: lo de Resultados con el periodo del mes es lo del Inicio y lo de su hoja de detalle, al peso, también
 * «Tu dinero del mes» del Inicio en sus partes (R2).
 */

beforeEach(function () {
    FakeAiGateway::install();
    // Viernes 20 de noviembre de 2026, 10:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
});

function crWorld($test, array $channels = ['whatsapp']): void
{
    $test->strategyWorld(channels: $channels);
    $test->wa = (string) DB::table('channel_accounts')->where('workspace_id', $test->ws->id)->where('channel', 'whatsapp')->value('id');
}

function crChat($test, string $name): string
{
    $contact = $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'phone' => '+57300'.random_int(1000000, 9999999)]));
    $id = strtoupper((string) Str::ulid());
    DB::table('conversations')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa,
        'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => now()->subHour(), 'created_at' => now()->subHour(), 'updated_at' => now()]);

    return $id;
}

function crMessage($test, string $conversation, string $direction, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('messages')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'conversation_id' => $conversation, 'channel' => 'whatsapp',
        'kind' => 'service', 'direction' => $direction, 'source_type' => 'inbox', 'status' => $direction === 'in' ? 'received' : 'sent',
        'created_at' => now()->subMinutes(30), 'updated_at' => now()]);

    return $id;
}

function crOrder($test, int $amount, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function crSummary($test, string $query = 'from=2026-11-01&to=2026-11-20&compare=previous'): array
{
    return $test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/analytics/summary?{$query}")->assertOk()->json('data');
}

it('da lo vendido por los chats del periodo, partido en IA y equipo, con el embudo y la nota promedio', function () {
    crWorld($this);
    $this->sellingSince('2026-08-03');
    $this->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));

    // Cuatro chats escribieron en el periodo; uno solo trae historial importado (no cuenta).
    [$ana, $beto, $caro, $dani, $old] = [crChat($this, 'Ana'), crChat($this, 'Beto'), crChat($this, 'Caro'), crChat($this, 'Dani'), crChat($this, 'Eva')];
    foreach ([$ana, $beto, $caro, $dani] as $chat) {
        crMessage($this, $chat, 'in');
    }
    crMessage($this, $old, 'in', ['source_type' => 'history']);

    // Tres con respuesta (la IA, el equipo y la app de WhatsApp); una que falló no cuenta.
    crMessage($this, $ana, 'out');
    $teamLink = crMessage($this, $beto, 'out');
    crMessage($this, $caro, 'out', ['source_type' => 'business_app', 'status' => 'received']);
    crMessage($this, $dani, 'out', ['status' => 'failed']);
    // La respuesta automática (bienvenida o ausencia, C10) tampoco: el chat sigue esperando a una persona.
    crMessage($this, $dani, 'out', ['idempotency_key' => 'auto:'.$dani.':msg']);

    // Con enlace o carrito: Beto (enlace rastreado del equipo) y Ana (carrito de la IA).
    DB::table('tracked_links')->insert(['code' => Str::random(8), 'workspace_id' => $this->ws->id, 'message_id' => $teamLink,
        'url' => 'https://tienda.test/p', 'created_at' => now()]);
    $aiOrder = crOrder($this, 70000);
    $cart = strtoupper((string) Str::ulid());
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => Str::random(20), 'status' => 'converted',
        'order_id' => $aiOrder, 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $ana, 'cart_id' => $cart,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'created_at' => now()->subMinutes(20), 'updated_at' => now()]);
    $this->inWs(fn () => ConversationEvent::record($this->ws->id, $beto, 'message', (string) $this->owner->id, ['message' => 'msg_'.$teamLink, 'type' => 'text']));
    crOrder($this, 30000, ['attributed_message_id' => $teamLink]);
    crOrder($this, 900000);                                                     // la tienda sola: no es de un chat

    // Notas de los chats: 4 y 2 → 3.
    foreach ([[$ana, 4], [$beto, 2]] as [$chat, $score]) {
        DB::table('ai_conversation_scores')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $chat,
            'score' => $score, 'resolution' => 'ai', 'sentiment' => 'neutral', 'scored_at' => now()->subMinutes(5), 'created_at' => now(), 'updated_at' => now()]);
    }

    $conv = crSummary($this)['conversations'];

    expect($conv)->toMatchArray(['state' => 'live', 'total' => 100000, 'orders' => 2])
        ->and($conv['ai'])->toEqual(['revenue' => 70000, 'orders' => 1])
        ->and($conv['team'])->toEqual(['revenue' => 30000, 'orders' => 1])
        ->and($conv['funnel'])->toBe(['chats' => 4, 'replied' => 3, 'linked' => 2, 'bought' => 2])
        ->and($conv['quality'])->toEqual(['scored' => 2, 'average' => 3])
        ->and($conv['previous'])->toEqual(['total' => 0, 'orders' => 0])
        ->and($conv['change_pct'])->toBeNull();

    // Una sola cifra: el Inicio y su hoja de detalle dicen lo mismo, al peso.
    $base = "/api/w/{$this->ws->publicId()}";
    $home = $this->actingAs($this->owner)->getJson("{$base}/home")->assertOk()->json('conversations.sales');
    $detail = $this->actingAs($this->owner)->getJson("{$base}/home/detail?metric=conversation_sales")->assertOk()->json();
    expect((float) $home['total'])->toEqual($conv['total'])
        ->and((float) $home['ai']['revenue'])->toEqual($conv['ai']['revenue'])
        ->and((float) $home['team']['revenue'])->toEqual($conv['team']['revenue'])
        ->and(collect($detail['rows'])->sum(fn ($r) => (float) $r['amount']))->toEqual($conv['total']);

    // Cada cifra de Resultados abre su hoja con las mismas fechas (0.33.0, R6): la lista cuenta lo mismo que la cifra.
    $range = 'period=range&from=2026-11-01&to=2026-11-20';
    foreach (['chats' => 4, 'replied' => 3, 'linked' => 2] as $step => $count) {
        $sheet = $this->actingAs($this->owner)->getJson("{$base}/home/detail?metric={$step}&{$range}")->assertOk()->json();
        expect($sheet['total'])->toBe($conv['funnel'][$step])->toBe($count)
            ->and($sheet['kind'])->toBe('conversations')
            ->and($sheet['from'])->toStartWith('2026-11-01T00:00:00')
            ->and($sheet['to'])->toStartWith('2026-11-21T00:00:00');
    }
    $sales = $this->actingAs($this->owner)->getJson("{$base}/home/detail?metric=conversation_sales&{$range}")->assertOk()->json();
    $ai = $this->actingAs($this->owner)->getJson("{$base}/home/detail?metric=ai_sales&{$range}")->assertOk()->json();
    expect($sales['total'])->toBe($conv['funnel']['bought'])
        ->and(collect($sales['rows'])->sum(fn ($r) => (float) $r['amount']))->toEqual($conv['total'])
        ->and(collect($ai['rows'])->sum(fn ($r) => (float) $r['amount']))->toEqual($conv['ai']['revenue']);
    // Otras fechas, otra lista: en octubre no hubo nada.
    expect($this->actingAs($this->owner)->getJson("{$base}/home/detail?metric=chats&period=range&from=2026-10-01&to=2026-10-31")->assertOk()->json('total'))->toBe(0);
    // Las fechas se piden y en orden.
    $this->actingAs($this->owner)->getJson("{$base}/home/detail?metric=chats&period=range")->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
    $this->actingAs($this->owner)->getJson("{$base}/home/detail?metric=chats&period=range&from=2026-11-20&to=2026-11-01")->assertUnprocessable()->assertJsonValidationErrors('to');
});

it('«Tu dinero del mes» del Inicio es lo de Resultados con «Este mes» y lo de cada hoja de detalle, al peso (R2)', function () {
    crWorld($this);
    $ana = crChat($this, 'Ana');
    $beto = crChat($this, 'Beto');
    crMessage($this, $ana, 'in');
    crMessage($this, $beto, 'in');
    $teamMsg = crMessage($this, $beto, 'out');
    $this->inWs(fn () => ConversationEvent::record($this->ws->id, $beto, 'message', (string) $this->owner->id, ['message' => 'msg_'.$teamMsg, 'type' => 'text']));

    $aiOrder = crOrder($this, 70000);                                           // la IA (carrito del chat)
    $cart = strtoupper((string) Str::ulid());
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => Str::random(20), 'status' => 'converted',
        'order_id' => $aiOrder, 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $ana, 'cart_id' => $cart,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'created_at' => now()->subMinutes(20), 'updated_at' => now()]);
    crOrder($this, 30000, ['attributed_message_id' => $teamMsg]);               // el equipo
    crOrder($this, 200000, ['attributed_flow_id' => strtoupper((string) Str::ulid())]);
    crOrder($this, 50000, ['attributed_campaign_id' => strtoupper((string) Str::ulid())]);
    crOrder($this, 40000, ['attributed_widget_id' => strtoupper((string) Str::ulid())]);
    crOrder($this, 900000);                                                     // la tienda sola
    crOrder($this, 12345, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => now()->subMonth()]); // octubre

    $base = "/api/w/{$this->ws->publicId()}";
    $home = $this->actingAs($this->owner)->getJson("{$base}/home")->assertOk()->json();
    $summary = crSummary($this, 'from=2026-11-01&to=2026-11-20&compare=previous');
    $detail = fn (string $metric) => collect($this->actingAs($this->owner)->getJson("{$base}/home/detail?metric={$metric}")->assertOk()->json('rows'))
        ->sum(fn ($r) => (float) $r['amount']);
    $parts = $home['money']['parts'];

    // El total: el Inicio, Resultados y su hoja de detalle.
    expect((float) $home['money']['total'])->toEqual(390000.0)
        ->and($summary['generated']['total'])->toEqual(390000.0)
        ->and($detail('generated'))->toEqual(390000.0);

    // Las partes suman el total y cada una es su hoja de detalle.
    expect((float) $parts['chats']['revenue'] + (float) $parts['flows']['revenue'] + (float) $parts['campaigns']['revenue'] + (float) $parts['other']['revenue'])->toEqual(390000.0)
        ->and((float) $parts['chats']['revenue'])->toEqual(100000.0)
        ->and((float) $parts['chats']['ai']['revenue'])->toEqual(70000.0)
        ->and((float) $parts['chats']['team']['revenue'])->toEqual(30000.0)
        ->and($parts['chats']['orders'])->toBe(2)
        ->and($detail('flow_sales'))->toEqual((float) $parts['flows']['revenue'])->toEqual(200000.0)
        ->and($detail('campaign_sales'))->toEqual((float) $parts['campaigns']['revenue'])->toEqual(50000.0)
        ->and($detail('other_sales'))->toEqual((float) $parts['other']['revenue'])->toEqual(40000.0)
        // Lo demás dice de qué módulo salió (0.59.0) y sus módulos suman lo demás.
        ->and(collect($parts['other']['modules'])->sum(fn ($m) => (float) $m['revenue']))->toEqual(40000.0)
        ->and(collect($parts['other']['modules'])->pluck('key')->every(fn ($k) => in_array($k, MoneyGenerated::MODULES, true)))->toBeTrue();

    // Lo de los chats es la cifra de «Ventas desde conversaciones» de Resultados y del bloque de conversaciones.
    expect((float) $parts['chats']['revenue'])->toEqual($summary['conversations']['total'])
        ->and((float) $home['conversations']['sales']['total'])->toEqual($summary['conversations']['total'])
        ->and($detail('conversation_sales'))->toEqual($summary['conversations']['total']);
});

it('la gráfica del dinero generado suma lo mismo que la cifra, por día y por capa, en Resultados y en el Inicio (0.61.0)', function () {
    crWorld($this);
    $this->sellingSince('2026-08-03');
    $ana = crChat($this, 'Ana');
    crMessage($this, $ana, 'in');
    $teamMsg = crMessage($this, $ana, 'out');
    $this->inWs(fn () => ConversationEvent::record($this->ws->id, $ana, 'message', (string) $this->owner->id, ['message' => 'msg_'.$teamMsg, 'type' => 'text']));
    crOrder($this, 30000, ['attributed_message_id' => $teamMsg]);                                                       // el chat, hoy (20 nov)
    crOrder($this, 200000, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => now()->subDays(2)]); // 18 nov
    crOrder($this, 50000, ['attributed_campaign_id' => strtoupper((string) Str::ulid()), 'paid_at' => now()->subDays(2)]);
    crOrder($this, 40000, ['attributed_widget_id' => strtoupper((string) Str::ulid())]);
    crOrder($this, 900000);                                                                                              // la tienda sola
    crOrder($this, 12345, ['attributed_flow_id' => strtoupper((string) Str::ulid()), 'paid_at' => now()->subMonth()]); // 20 oct

    $summary = crSummary($this, 'from=2026-11-01&to=2026-11-20&compare=previous');
    $series = collect($summary['generated_series']);
    $day = fn (string $date) => $series->firstWhere('date', $date);

    expect($series)->toHaveCount(20)
        ->and($series->sum('total'))->toEqual($summary['generated']['total'])->toEqual(320000.0)
        ->and($series->sum('orders'))->toBe($summary['generated']['orders'])
        ->and($day('2026-11-18'))->toMatchArray(['total' => 250000.0, 'flows' => 200000.0, 'campaigns' => 50000.0, 'chats' => 0.0, 'other' => 0.0, 'orders' => 2])
        ->and($day('2026-11-20'))->toMatchArray(['total' => 70000.0, 'chats' => 30000.0, 'other' => 40000.0])
        ->and($series->every(fn ($r) => abs($r['chats'] + $r['flows'] + $r['campaigns'] + $r['other'] - $r['total']) < 0.001))->toBeTrue()
        // El periodo de comparación (12 al 31 de octubre), alineado por posición: el 20 de octubre es la novena fila.
        ->and(collect($summary['generated_previous'])->sum('total'))->toEqual(12345.0)
        ->and($summary['generated_previous'][8])->toEqual(['date' => '2026-10-20', 'total' => 12345.0]);

    // Sin comparación no hay serie anterior; por semana, las filas empiezan el lunes.
    $weekly = crSummary($this, 'from=2026-09-01&to=2026-11-20&compare=none');
    expect($weekly['generated_previous'])->toBeNull()
        ->and(collect($weekly['generated_series'])->sum('total'))->toEqual($weekly['generated']['total'])
        ->and(collect($weekly['generated_series'])->pluck('date')->contains('2026-11-16'))->toBeTrue();

    // «Tu dinero del mes» del Inicio: cada día del mes hasta hoy y cada día del mes anterior completo.
    $daily = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('money.daily');
    expect($daily['current'])->toHaveCount(20)
        ->and(array_sum($daily['current']))->toEqual(320000.0)
        ->and($daily['current'][17])->toEqual(250000.0)
        ->and($daily['previous'])->toHaveCount(31)
        ->and($daily['previous'][19])->toEqual(12345.0)
        ->and($daily['days_in_month'])->toBe(30);
});

it('sin chats dice qué hacer: conectar WhatsApp, prender el agente o esperar, nunca ceros sueltos', function () {
    crWorld($this, []);
    expect(crSummary($this)['conversations'])->toMatchArray(['state' => 'connect', 'total' => 0]);

    $this->channel('whatsapp');
    $this->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => false, 'default_mode' => 'off', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    expect(crSummary($this, 'from=2026-11-02&to=2026-11-20&compare=none')['conversations'])->toMatchArray(['state' => 'agent_off', 'previous' => null]);

    DB::table('ai_agent_settings')->where('workspace_id', $this->ws->id)->update(['enabled' => true, 'default_mode' => 'auto']);
    expect(crSummary($this, 'from=2026-11-03&to=2026-11-20&compare=none')['conversations']['state'])->toBe('quiet');
});

it('no cuenta los chats ni las ventas de otro espacio de trabajo', function () {
    crWorld($this);
    $mine = $this->ws;
    $owner = $this->owner;
    $site = $this->site;
    crWorld($this);                                                            // otro negocio con sus chats
    $other = crChat($this, 'Otra');
    crMessage($this, $other, 'in');
    crOrder($this, 50000, ['attributed_message_id' => crMessage($this, $other, 'out')]);

    [$this->ws, $this->owner, $this->site] = [$mine, $owner, $site];
    $conv = crSummary($this)['conversations'];
    expect($conv['funnel'])->toBe(['chats' => 0, 'replied' => 0, 'linked' => 0, 'bought' => 0])
        ->and($conv['total'])->toEqual(0);
});
