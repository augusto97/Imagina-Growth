<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * El Inicio (docs/diseno/rediseno-v2.md §5): dinero generado del mes y del anterior por estrategia, el potencial
 * cuando no hay dinero, «Para hoy», las estrategias activas y sugeridas, los KPI con su serie y los avisos del sitio.
 */

beforeEach(function () {
    FakeAiGateway::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
});

function strategyHome($test): array
{
    return $test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/home")->assertOk()->json();
}

function strategyPaidOrder($test, string $amount, ?string $flowId = null, ?CarbonImmutable $at = null): void
{
    $at ??= now();
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => $at, 'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount,
        'attributed_flow_id' => $flowId, 'created_at' => $at, 'updated_at' => $at]);
}

it('un negocio nuevo: la tarjeta de progreso, conectar la web primero y nada de dinero todavía', function () {
    $this->strategyWorld(site: false, channels: []);
    $res = strategyHome($this);
    expect($res['setup'])->toMatchArray(['status' => 'not_started', 'visible' => true, 'current_step' => 'business', 'completed' => 0, 'total' => 6])
        ->and($res['money']['total'])->toBe('0.00')->and($res['money']['low'])->toBeTrue()
        // Conectar la web lo dice la tarjeta de la configuración, que está arriba: «Para hoy» no lo repite (0.89.0).
        ->and($res['today'])->toMatchArray(['points' => [], 'more' => []])->and($res['today']['quiet']['text'])->toBe('')
        // Las sugerencias dejaron de ser una tarjeta (0.89.0): la que conviene prender es un punto de «Para hoy».
        ->and($res['strategies'])->toBe(['active' => []])
        ->and($res['health'])->toBe([])
        ->and($res['greeting'])->toHaveKey('name');
});

it('el dinero generado del mes y del anterior con el desglose por estrategia', function () {
    $this->strategyWorld();
    $this->sellingSince('2026-08-03');
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    $flow = $this->inWs(fn () => Flow::query()->where('template_key', 'abandoned_cart')->value('id'));
    strategyPaidOrder($this, '300000.00', $flow);
    strategyPaidOrder($this, '100000.00', $flow, CarbonImmutable::parse('2026-10-15 12:00', 'America/Bogota'));
    strategyPaidOrder($this, '700000.00');  // venta del negocio que no generó la plataforma
    DB::table('sites')->where('id', $this->site->id)->update(['last_event_at' => now()->addMinutes(2)]);

    $res = strategyHome($this);
    expect($res['money'])->toMatchArray(['total' => '300000.00', 'orders' => 1, 'store_total' => '1000000.00', 'share_pct' => 30.0, 'change_pct' => 200.0, 'low' => false])
        ->and($res['money']['previous']['total'])->toBe('100000.00')
        ->and($res['money']['breakdown'])->toBe([['strategy' => 'abandoned_cart', 'bucket' => 'other_flows', 'revenue' => '300000.00', 'orders' => 1, 'name' => 'Recupera carritos abandonados']])
        ->and($res['potential'])->toBeNull()
        // Las activas, de la que más generó a la que menos (los avisos de stock vienen prendidos en una tienda).
        ->and(collect($res['strategies']['active'])->pluck('key')->all())->toBe(['abandoned_cart', 'back_in_stock'])
        ->and($res['strategies']['active'][0]['result']['revenue'])->toBe('300000.00')
        ->and($res['kpis']['kind'])->toBe('store')
        ->and($res['kpis']['applicable'])->toBe(['revenue', 'orders', 'new_customers', 'returning_customers'])
        ->and(array_keys($res['kpis']['metrics']))->toBe(['revenue', 'orders', 'new_customers', 'returning_customers'])
        ->and($res['kpis']['definitions']['revenue'])->toMatchArray(['unit' => 'money', 'label' => 'Ventas'])
        ->and($res['kpis']['series'])->toHaveCount(30)
        ->and($res['kpis']['series'][29])->toHaveKeys(['date', 'revenue', 'orders']);
});

it('un número grande de «Para hoy» lleva su separador de miles (0.84.0, R36)', function () {
    $this->strategyWorld(site: false);
    $this->ws->forceFill(['vertical' => 'health'])->save();
    $ids = array_map(fn () => [strtoupper((string) Str::ulid()), strtoupper((string) Str::ulid())], range(1, 1000));
    foreach (array_chunk($ids, 500) as $chunk) {
        DB::table('contacts')->insert(array_map(fn ($id) => ['id' => $id[0], 'workspace_id' => $this->ws->id, 'created_at' => now(), 'updated_at' => now()], $chunk));
        DB::table('leads')->insert(array_map(fn ($id) => ['id' => $id[1], 'workspace_id' => $this->ws->id, 'contact_id' => $id[0], 'origin' => 'form', 'stage' => 'new', 'temperature' => 'hot',
            'created_at' => now(), 'updated_at' => now(), 'last_activity_at' => now()], $chunk));
    }
    $today = strategyHome($this)['today'];
    expect(collect([...$today['points'], ...$today['more']])->firstWhere('key', 'contact_leads')['title'])->toBe('1.000 posibles clientes por atender hoy');
});

it('sin dinero generado muestra el potencial con datos reales y lo sugiere para hoy', function () {
    $this->strategyWorld();
    foreach (range(1, 6) as $i) {
        DB::table('carts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => 'c'.$i,
            'status' => 'abandoned', 'subtotal' => 700000, 'subtotal_ws' => 700000, 'abandoned_at' => now()->subDays(2), 'last_activity_at' => now()->subDays(2),
            'created_at' => now(), 'updated_at' => now()]);
    }
    $res = strategyHome($this);
    expect($res['potential'])->toMatchArray(['strategy' => 'abandoned_cart', 'count' => 6, 'value' => '4200000.00', 'status' => 'available'])
        ->and($res['potential']['summary'])->toContain('6 carritos abandonados por $4.200.000');
    $suggest = collect($res['today']['points'])->firstWhere('key', 'activate_strategy:abandoned_cart');
    expect($suggest)->toMatchArray(['fix' => ['kind' => 'flow', 'to' => 'estrategias/abandoned_cart'], 'action' => 'Prender'])
        // Un estimado va redondeado y dice de dónde sale.
        ->and($suggest['why'])->toBe('En los últimos 30 días hubo 6 carritos abandonados por $4.200.000. Con que compre el 5 %, serían unos $210.000.');
});

it('«Para hoy» trae tres puntos como mucho, uno por grupo, y los demás aparte (0.89.0)', function () {
    $this->strategyWorld(channels: ['email', 'whatsapp']);
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email')->update(['status' => 'disconnected']);
    $account = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
    foreach (range(1, 2) as $i) {
        DB::table('conversations')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => strtoupper((string) Str::ulid()),
            'channel_account_id' => $account, 'status' => 'open', 'awaiting_since' => now()->subMinutes(30 * $i), 'created_at' => now(), 'updated_at' => now()]);
    }
    // Un hallazgo que pide prender el carrito abandonado, que ya está prendido, no sale para hoy.
    DB::table('insights')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'detector_key' => 'essential_flow_inactive', 'severity' => 'critical',
        'title' => 'Sin el carrito abandonado', 'facts' => json_encode([]), 'estimated_impact_ws' => 999999, 'status' => 'new',
        'recommended_action' => json_encode(['kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart'], 'to' => 'flujos']), 'created_at' => now(), 'updated_at' => now()]);
    foreach (['critical', 'warning', 'opportunity', 'info'] as $i => $severity) {
        DB::table('insights')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'detector_key' => 'd'.$i, 'severity' => $severity,
            'title' => 'Hallazgo '.$severity, 'facts' => json_encode([]), 'estimated_impact_ws' => 100000 * ($i + 1), 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
    }

    $res = strategyHome($this);
    $today = $res['today'];
    // El correo caído afecta al carrito abandonado y a los avisos de stock: es una sola cosa por arreglar.
    expect(array_column($today['points'], 'title'))->toBe(['2 estrategias necesitan tu atención', 'Hallazgo critical'])
        ->and(array_column($today['more'], 'title'))->toBe(['Hallazgo opportunity', 'Hallazgo warning'])
        ->and($today['points'][0])->toMatchArray(['key' => 'strategy_attention:channel_down', 'fix' => ['kind' => 'link', 'to' => 'estrategias'], 'dismissible' => false])
        ->and($today['points'][0]['why'])->toContain('desconectado')
        ->and($today['points'][1]['why'])->toBe('Calculamos que hay unos $100.000 en juego.')
        // Quién espera va en su bloque, con «Atender»; aquí no ocupa un lugar (0.84.0).
        ->and($res['conversations']['waiting']['count'])->toBe(2);
});

it('un negocio sin tienda ve contactos, primera respuesta, citas, cierre y valor ganado, sin pedidos ni carritos', function () {
    $this->strategyWorld();
    DB::table('sites')->where('id', $this->site->id)->update(['platform' => 'wordpress']);
    $lead = fn (array $row) => DB::table('leads')->insert($row + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id,
        'contact_id' => strtoupper((string) Str::ulid()), 'stage' => 'new', 'updated_at' => now()]);
    $lead(['origin' => 'form', 'stage' => 'won', 'won_at' => now(), 'value_ws' => '1500000.00', 'created_at' => now()->subHours(5), 'first_response_at' => now()->subHours(5)->addMinutes(10)]);
    $lead(['origin' => 'whatsapp', 'created_at' => now()->subHours(3), 'first_response_at' => now()->subHours(3)->addMinutes(30)]);
    $lead(['origin' => 'whatsapp', 'stage' => 'lost', 'lost_at' => now(), 'created_at' => now()->subHours(2)]);
    $service = strtoupper((string) Str::ulid());
    foreach (['completed', 'booked'] as $status) {
        DB::table('appointments')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => strtoupper((string) Str::ulid()),
            'service_id' => $service, 'starts_at' => now()->subHour(), 'ends_at' => now(), 'status' => $status, 'manage_token' => Str::random(32),
            'created_at' => now()->subDay(), 'updated_at' => now()]);
    }

    $res = strategyHome($this);
    $kpis = $res['kpis'];
    expect($res['business_type'])->toBe('services')
        ->and($kpis['kind'])->toBe('services')
        ->and($kpis['applicable'])->toBe(['leads', 'first_response_minutes', 'appointments_booked', 'appointments_attended', 'close_rate', 'won_value'])
        ->and($kpis['definitions']['first_response_minutes'])->toMatchArray(['unit' => 'minutes', 'label' => 'Primera respuesta'])
        ->and($kpis['definitions']['close_rate']['unit'])->toBe('percent')
        ->and($kpis['metrics']['leads']['value'])->toEqual(3)
        ->and($kpis['metrics']['first_response_minutes']['value'])->toEqual(20)
        ->and($kpis['metrics']['appointments_booked']['value'])->toEqual(2)
        ->and($kpis['metrics']['appointments_attended']['value'])->toEqual(1)
        ->and($kpis['metrics']['close_rate']['value'])->toEqual(50)
        ->and($kpis['metrics']['won_value']['value'])->toEqual(1500000)
        ->and(array_keys($kpis['metrics']))->not->toContain('orders')
        ->and($kpis['series_keys'])->toBe(['leads', 'won_value'])
        ->and($kpis['series'][29])->toHaveKeys(['date', 'leads', 'won_value'])
        ->and($kpis['lead_sources'])->toBe([['origin' => 'whatsapp', 'label' => 'WhatsApp', 'count' => 2], ['origin' => 'form', 'label' => 'Formularios de tu web', 'count' => 1]])
        // «Responde rápido a los leads» no está encendida: lo ganado es de los contactos, no de la estrategia (0.75.0).
        ->and($res['money']['breakdown'][0])->toMatchArray(['strategy' => null, 'bucket' => 'leads', 'revenue' => '1500000.00'])
        // Nada de carritos ni pedidos en lo que se le sugiere.
        ->and(json_encode($res['today'], JSON_UNESCAPED_UNICODE))->not->toContain('carrito')->not->toContain('pedido');
});

it('una tienda + servicios ve los dos grupos de KPI', function () {
    $this->strategyWorld();
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/onboarding", ['business_type' => 'both'])->assertOk();
    $kpis = strategyHome($this)['kpis'];
    expect($kpis['kind'])->toBe('both')
        ->and($kpis['applicable'])->toBe(['revenue', 'orders', 'new_customers', 'returning_customers', 'leads', 'first_response_minutes', 'appointments_booked',
            'appointments_attended', 'close_rate', 'won_value'])
        ->and($kpis['series'][0])->toHaveKeys(['date', 'revenue', 'orders', 'leads', 'won_value']);
});

it('la caché se invalida al activar o pausar y no se mezcla entre espacios de trabajo', function () {
    $this->strategyWorld();
    $active = fn () => collect(strategyHome($this)['strategies']['active'])->pluck('key')->all();
    expect($active())->not->toContain('abandoned_cart');
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    expect($active())->toContain('abandoned_cart');
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/pause'))->assertOk();
    expect($active())->not->toContain('abandoned_cart');

    $mine = [$this->ws, $this->owner];
    $this->strategyWorld();
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    [$this->ws, $this->owner] = $mine;
    expect($active())->not->toContain('abandoned_cart');
});

it('permisos: el Inicio pide ver los tableros', function () {
    $this->strategyWorld();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($agent)->getJson("/api/w/{$this->ws->publicId()}/home")->assertForbidden();
    $this->actingAs($viewer)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk();
});
