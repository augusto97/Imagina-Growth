<?php

use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Api\Support\ApiContext;
use App\Domain\Intelligence\Ai\Features\AskData\MetricQueryTool;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Mcp\GrowthServer;
use App\Domain\Mcp\Tools\GetKpisTool;
use App\Domain\Mcp\Tools\RunMetricQueryTool;
use App\Domain\Messaging\Push\Queries\PushStats;
use App\Domain\Onsite\Queries\WidgetStats;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Workspaces\Enums\AccountType;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

uses(StrategyFixtures::class);

/*
 * La misma cifra en todas las pantallas (0.76.0): «Ventas» y «Dinero generado» del mes con los mismos datos en el Inicio,
 * Resultados, Estrategias, el informe semanal y el mensual, el panel de agencia, la API pública, el servidor MCP y
 * «Pregúntale a tus datos»; el porcentaje sale de esas dos cifras y «este mes» se compara con los mismos días del mes pasado.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    FakeAiGateway::install();
    apiEntitlements();
    // Viernes 20 de noviembre de 2026, 10:30 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:30', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->ws->account->forceFill(['type' => AccountType::Agency])->save();
    DB::table('account_user')->updateOrInsert(['account_id' => $this->ws->account_id, 'user_id' => $this->owner->id], ['role' => 'agency_owner']);
    $this->owner = $this->owner->refresh();
});

function sameUlid(): string
{
    return strtoupper((string) Str::ulid());
}

function sameAt(string $local): CarbonImmutable
{
    return CarbonImmutable::parse($local, 'America/Bogota')->utc();
}

/** Un pedido hecho en una fecha y pagado en otra; con `flow`, lo trajo una automatización. */
function sameOrder($test, int $total, string $created, ?string $paid, array $extra = []): string
{
    $id = sameUlid();
    DB::table('orders')->insert($extra + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) random_int(1, 999_999_999),
        'status' => 'processing', 'is_paid' => $paid !== null, 'paid_at' => $paid !== null ? sameAt($paid) : null, 'currency' => 'COP', 'total' => $total, 'total_ws' => $total,
        'net_ws' => $total, 'is_first_order' => true, 'contact_id' => sameUlid(), 'channel_last' => 'paid_social', 'created_at' => sameAt($created), 'updated_at' => now()]);

    return $id;
}

/** Un cobro por enlace pagado: `charge` cuenta solo, `lead` ya cuenta en el lead que ganó. */
function sameCharge($test, int $amount, string $paid, string $countsIn = 'charge', ?string $lead = null, ?string $workspaceId = null): void
{
    DB::table('payment_links')->insert(['id' => sameUlid(), 'workspace_id' => $workspaceId ?? $test->ws->id, 'payment_account_id' => sameUlid(), 'provider' => 'mercado_pago', 'contact_id' => sameUlid(),
        'lead_id' => $lead, 'concept' => 'Anticipo', 'amount' => $amount, 'paid_amount' => $amount, 'currency' => 'COP', 'status' => 'paid', 'paid_at' => sameAt($paid),
        'counts_in' => $countsIn, 'created_via' => 'inbox', 'created_at' => sameAt($paid), 'updated_at' => now()]);
}

function sameLead($test, string $origin, ?int $value, ?string $won, array $extra = []): string
{
    $id = sameUlid();
    DB::table('leads')->insert($extra + ['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => sameUlid(), 'origin' => $origin, 'stage' => $won !== null ? 'won' : 'new',
        'value_ws' => $value, 'won_at' => $won !== null ? sameAt($won) : null, 'created_at' => sameAt('2026-10-10 09:00'), 'updated_at' => now()]);

    return $id;
}

/** @return array<string, array{ventas: float, generado?: float, pct?: float}> la cifra del mes en cada pantalla */
function sameFigures($test): array
{
    $ws = $test->ws;
    $w = '/api/w/'.$ws->publicId();
    $get = fn (string $path) => $test->actingAs($test->owner)->getJson($w.$path)->assertOk()->json();
    $home = $get('/home');
    $detail = $get('/home/detail?metric=sales&period=month');
    $range = 'from=2026-11-01&to=2026-11-20';
    $summary = $get('/analytics/summary?'.$range)['data'];
    $overview = $get('/analytics/overview?'.$range)['data'];
    $agency = collect($get('/agency/overview')['clients'])->firstWhere('id', $ws->publicId());
    $strategies = $get('/strategies');
    $monthly = app(CurrentWorkspace::class)->run($ws, fn () => app(MonthlyReportFacts::class)->build($ws, CarbonImmutable::now('America/Bogota')));
    $ask = $test->inWs(fn () => app(MetricQueryTool::class, ['workspace' => $ws])->run(['metrics' => ['revenue', 'orders_revenue', 'links_revenue', 'won_revenue'], 'dimensions' => [], 'from' => '2026-11-01', 'to' => '2026-11-20']));
    [$token] = apiToken($ws, ['analytics:read']);
    $api = $test->getJson('/api/v1/analytics/kpis?month=2026-11', apiHeaders($token))->assertOk()->json();
    $query = $test->postJson('/api/v1/analytics/query', ['metrics' => ['revenue'], 'from' => '2026-11-01', 'to' => '2026-11-20'], apiHeaders($token))->assertOk()->json();

    return [
        'Inicio, tu negocio' => ['ventas' => (float) $home['kpis']['metrics']['revenue']['value'], 'antes' => (float) $home['kpis']['metrics']['revenue']['previous']],
        'Inicio, tu dinero' => ['ventas' => (float) $home['money']['store_total'], 'generado' => (float) $home['money']['total'], 'pct' => (float) $home['money']['share_pct'], 'generado_antes' => (float) $home['money']['previous']['total']],
        'Inicio, detalle' => ['ventas' => (float) array_sum(array_map(fn (array $r) => (float) $r['amount'], $detail['rows']))],
        'Inicio, detalle por partes' => ['ventas' => (float) array_sum(array_map(fn (array $p) => (float) $p['total'], $detail['parts']))],
        'Resultados, resumen' => ['ventas' => (float) $summary['sales']['totals']['revenue'], 'antes' => (float) $summary['sales']['compare']['revenue'], 'generado' => (float) $summary['generated']['total'],
            'pct' => (float) $summary['generated']['share_pct'], 'generado_antes' => (float) $summary['generated']['previous']['total']],
        'Resultados, por día' => ['ventas' => (float) array_sum(array_column($summary['series'], 'revenue'))],
        'Resultados, ventas' => ['ventas' => (float) $overview['kpis']['revenue'], 'antes' => (float) $overview['compare']['revenue'], 'generado' => (float) $overview['attributed']['revenue'], 'pct' => (float) $overview['attributed']['share_pct']],
        'Estrategias' => ['generado' => (float) collect($strategies['data'])->sum(fn (array $s) => (float) ($s['result']['revenue'] ?? 0)) + (float) collect($home['money']['breakdown'])->whereNull('strategy')->sum(fn (array $b) => (float) $b['revenue'])],
        'Agencia' => ['generado' => (float) $agency['money']['total'], 'generado_antes' => (float) $agency['money']['previous_total']],
        'Informe mensual' => ['ventas' => (float) collect($monthly['kpis'])->firstWhere('clave', 'ventas')['valor'], 'antes' => (float) collect($monthly['kpis'])->firstWhere('clave', 'ventas')['anterior'],
            'generado' => (float) $monthly['dinero_generado']['total'], 'pct' => (float) $monthly['dinero_generado']['participacion_pct'], 'generado_antes' => (float) $monthly['dinero_generado']['mes_anterior']],
        'Informe mensual, portada' => ['ventas' => (float) $monthly['dinero_generado']['ventas_tienda']],
        'API, kpis' => ['ventas' => (float) $api['kpis']['revenue'], 'antes' => (float) $api['compare']['revenue']],
        'API, consulta' => ['ventas' => (float) $query['totals']['revenue'], 'antes' => (float) $query['compare_totals']['revenue']],
        'Pregúntale a tus datos' => ['ventas' => (float) $ask['totales']['revenue'], 'antes' => (float) $ask['totales_comparacion']['revenue']],
        'Pregúntale a tus datos, por partes' => ['ventas' => (float) ($ask['totales']['orders_revenue'] + $ask['totales']['links_revenue'] + $ask['totales']['won_revenue'])],
    ];
}

/** Compara una cifra en todas las pantallas que la muestran; si no cuadra, el mensaje dice cuál. */
function sameExpect(array $figures, string $key, float $value): void
{
    $shown = array_map(fn (array $f) => $f[$key], array_filter($figures, fn (array $f) => array_key_exists($key, $f)));
    expect($shown)->toEqual(array_fill_keys(array_keys($shown), $value));
}

it('«Ventas», «Dinero generado», su porcentaje y su comparación dicen lo mismo en todas las pantallas', function () {
    $flow = sameUlid();
    // Este mes: un pedido hecho en octubre y pagado en noviembre (lo trajo una automatización) y uno de la tienda sola.
    sameOrder($this, 300000, '2026-10-28 09:00', '2026-11-03 10:00', ['attributed_flow_id' => $flow]);
    sameOrder($this, 500000, '2026-11-10 09:00', '2026-11-10 09:05');
    // Un cobro por enlace del chat, y uno que ganó un lead (ya cuenta en el lead: no se suma otra vez).
    sameCharge($this, 80000, '2026-11-12 11:00');
    // En un embudo propio la etapa ganada puede llamarse de otra forma: lo que cuenta es la fecha en que se ganó.
    $lead = sameLead($this, 'whatsapp', 120000, '2026-11-14 15:00', ['stage' => 'cerrado']);
    sameCharge($this, 120000, '2026-11-14 15:00', 'lead', $lead);
    // Lo que no es una venta de este mes: sin pagar, hecho en noviembre y pagado en diciembre no existe aún, reembolsado, un
    // lead que ganó un pedido (ya cuenta como pedido) y lo de otro negocio.
    sameOrder($this, 999000, '2026-11-11 09:00', null);
    sameOrder($this, 888000, '2026-11-11 09:00', '2026-11-11 09:05', ['status' => 'refunded']);
    sameLead($this, 'form', 500000, '2026-11-10 09:05', ['won_order_id' => sameUlid()]);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    sameCharge($this, 777000, '2026-11-12 11:00', 'charge', null, $other->id);
    $this->sellingSince('2026-08-03');
    // El mes pasado: dentro de los mismos días (hasta el 20 a las 10:00), y después (no se compara con eso).
    sameOrder($this, 200000, '2026-10-05 09:00', '2026-10-05 09:05', ['attributed_flow_id' => $flow]);
    sameCharge($this, 50000, '2026-10-06 09:00');
    sameOrder($this, 700000, '2026-10-20 12:00', '2026-10-20 12:05', ['attributed_flow_id' => $flow]);
    sameOrder($this, 900000, '2026-10-29 12:00', '2026-10-29 12:05');

    $figures = sameFigures($this);
    // 300.000 + 500.000 + 80.000 + 120.000; generado: el del flujo, el cobro del chat y el lead de WhatsApp.
    sameExpect($figures, 'ventas', 1000000.0);
    sameExpect($figures, 'generado', 500000.0);
    sameExpect($figures, 'pct', 50.0);
    sameExpect($figures, 'antes', 250000.0);
    sameExpect($figures, 'generado_antes', 250000.0);

    // El servidor MCP usa la misma consulta de la API.
    [, $client] = apiToken($this->ws, ['analytics:read'], 'mcp', 'Claude');
    request()->attributes->set(ApiContext::ATTRIBUTE, $client);
    app(CurrentWorkspace::class)->set($this->ws);
    GrowthServer::tool(GetKpisTool::class, ['month' => '2026-11'])->assertOk()->assertSee(['"revenue":1000000', '"revenue":250000', '"orders":2']);
    GrowthServer::tool(RunMetricQueryTool::class, ['metrics' => ['revenue'], 'from' => '2026-11-01', 'to' => '2026-11-20'])->assertOk()->assertSee(['"totals":{"revenue":1000000', '"compare":"month"']);
});

it('un negocio que se paga por partes suma cada pago en su fecha, igual en todas las pantallas (0.85.0)', function () {
    $this->sellingSince('2026-08-03');
    // Vale 900.000: pagó 200.000 en octubre, lo que lo dejó ganado, y 300.000 este mes. Los 400.000 que faltan no suman todavía.
    $parts = sameLead($this, 'whatsapp', 900000, '2026-10-06 11:00', ['won_by_payment' => true]);
    sameCharge($this, 200000, '2026-10-06 11:00', 'lead', $parts);
    sameCharge($this, 300000, '2026-11-12 11:00', 'lead', $parts);
    // Este lo marcó ganado el equipo por 400.000: ese día sumó completo y su pago no suma otra vez.
    $team = sameLead($this, 'whatsapp', 400000, '2026-11-13 09:00');
    sameCharge($this, 100000, '2026-11-14 09:00', 'lead', $team);

    $figures = sameFigures($this);
    sameExpect($figures, 'ventas', 700000.0);
    sameExpect($figures, 'generado', 700000.0);
    sameExpect($figures, 'pct', 100.0);
    sameExpect($figures, 'antes', 200000.0);
    sameExpect($figures, 'generado_antes', 200000.0);
    $detail = $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/home/detail?metric=sales&period=month')->assertOk()->json();
    expect($detail['parts'])->toBe([['kind' => 'charge', 'total' => '300000.00', 'count' => 1], ['kind' => 'lead', 'total' => '400000.00', 'count' => 1]])->and($detail['total'])->toBe(2);
});

it('«Clientes nuevos» es el primer pedido pagado, por su fecha de pago, en el Inicio, Resultados, Clientes y las cohortes (0.84.0)', function () {
    // Ana compró el 31 de octubre y pagó el 2 de noviembre; Beto, todo en noviembre; Caro pidió y no ha pagado.
    foreach ([['2026-10-31 20:00', '2026-11-02 09:00'], ['2026-11-10 09:00', '2026-11-10 09:05'], ['2026-11-12 09:00', null]] as [$created, $paid]) {
        $contact = sameUlid();
        DB::table('contacts')->insert(['id' => $contact, 'workspace_id' => $this->ws->id, 'lifecycle_stage' => 'customer', 'orders_count' => $paid !== null ? 1 : 0,
            'first_order_at' => $paid !== null ? sameAt($created) : null, 'created_at' => sameAt($created), 'updated_at' => now()]);
        sameOrder($this, 100000, $created, $paid, ['contact_id' => $contact, 'is_first_order' => $paid !== null, 'order_index' => $paid !== null ? 1 : null]);
    }
    $w = '/api/w/'.$this->ws->publicId();
    $get = fn (string $path) => $this->actingAs($this->owner)->getJson($w.$path)->assertOk()->json();
    $range = 'from=2026-11-01&to=2026-11-20';

    expect([
        'Inicio' => (int) $get('/home')['kpis']['metrics']['new_customers']['value'],
        'Resultados' => $get('/analytics/summary?'.$range)['data']['sales']['totals']['new_customers'],
        'Clientes' => collect($get('/sections/customers')['figures'])->firstWhere('key', 'new_customers')['value'],
        'Cohortes' => collect($get('/analytics/customers?'.$range)['data']['cohorts'])->firstWhere('cohort', '2026-11')['customers'],
    ])->toBe(['Inicio' => 2, 'Resultados' => 2, 'Clientes' => 2, 'Cohortes' => 2]);
});

it('las cohortes dicen qué dato va a medias: el del mes en curso (0.84.0)', function () {
    // Hoy es 20 de noviembre: de quienes empezaron en octubre todavía faltan 10 días para saber cuántos volvieron al mes siguiente.
    foreach (['2026-09', '2026-10', '2026-11'] as $month) {
        sameOrder($this, 100000, $month.'-05 09:00', $month.'-05 09:05', ['order_index' => 1]);
    }
    $data = $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/analytics/customers?from=2026-11-01&to=2026-11-20')->assertOk()->json('data.cohorts');
    expect(collect($data)->mapWithKeys(fn (array $c) => [$c['cohort'] => $c['running']])->all())->toBe(['2026-09' => 2, '2026-10' => 1, '2026-11' => 0]);
});

it('al tocar «Ventas» se ve de qué está hecha: pedidos, cobros por enlace y clientes ganados', function () {
    sameOrder($this, 300000, '2026-10-28 09:00', '2026-11-03 10:00');
    sameCharge($this, 80000, '2026-11-12 11:00');
    sameLead($this, 'manual', 40000, '2026-11-13 11:00');

    $w = '/api/w/'.$this->ws->publicId();
    foreach (['period=month', 'period=range&from=2026-11-01&to=2026-11-20'] as $period) {
        $detail = $this->actingAs($this->owner)->getJson("{$w}/home/detail?metric=sales&{$period}")->assertOk()->json();
        expect($detail['parts'])->toBe([
            ['kind' => 'order', 'total' => '300000.00', 'count' => 1],
            ['kind' => 'charge', 'total' => '80000.00', 'count' => 1],
            ['kind' => 'lead', 'total' => '40000.00', 'count' => 1],
        ])->and($detail['total'])->toBe(3)
            ->and(collect($detail['rows'])->pluck('by', 'kind')->all())->toBe(['lead' => 'direct', 'charge' => 'inbox', 'order' => 'direct']);
    }
});

it('el informe semanal suma por fecha de pago y con los cobros, como el resto', function () {
    sameOrder($this, 300000, '2026-10-28 09:00', '2026-11-10 10:00');
    sameOrder($this, 999000, '2026-11-11 09:00', '2026-11-17 10:00');   // hecho esa semana, pagado después
    sameCharge($this, 80000, '2026-11-12 11:00');
    $numbers = collect(app(WeeklyReport::class)->facts($this->ws, CarbonImmutable::parse('2026-11-09', 'America/Bogota'))['numbers'])->keyBy('metric');

    expect($numbers['revenue']['value'])->toBe(380000.0)
        ->and($numbers['orders']['value'])->toBe(1.0)
        ->and($numbers['aov']['value'])->toBe(300000.0);
});

it('al partir «Ventas» por canal las filas suman el total y con un filtro cuentan solo los pedidos', function () {
    sameOrder($this, 300000, '2026-11-02 09:00', '2026-11-03 10:00');
    sameCharge($this, 80000, '2026-11-12 11:00');
    $run = fn (array $input) => $this->inWs(fn () => app(MetricQueryTool::class, ['workspace' => $this->ws])->run($input + ['from' => '2026-11-01', 'to' => '2026-11-20', 'compare' => 'none']));

    $byChannel = $run(['metrics' => ['revenue', 'orders'], 'dimensions' => ['channel']]);
    expect(collect($byChannel['filas'])->pluck('revenue', 'channel')->all())->toEqual(['paid_social' => 300000.0, 'unknown' => 80000.0])
        ->and($byChannel['totales']['revenue'])->toEqual(380000.0);
    expect($run(['metrics' => ['revenue'], 'dimensions' => [], 'channel' => 'paid_social'])['totales']['revenue'])->toEqual(300000.0);
});

it('«este mes» se compara de entrada con los mismos días del mes pasado; 7, 30 y 90 días, con el periodo anterior', function () {
    $compare = fn (string $from, string $to, ?string $mode = null) => array_values(Period::make('America/Bogota', $from, $to, $mode)->toArray()['compare']);

    expect($compare('2026-11-01', '2026-11-20'))->toBe(['month', '2026-10-01', '2026-10-20'])
        ->and($compare('2026-10-01', '2026-10-31'))->toBe(['month', '2026-09-01', '2026-09-30'])   // un mes completo, contra el anterior completo
        ->and($compare('2026-10-22', '2026-11-20'))->toBe(['previous', '2026-09-22', '2026-10-21'])
        ->and($compare('2026-11-14', '2026-11-20'))->toBe(['previous', '2026-11-07', '2026-11-13'])
        ->and($compare('2026-11-01', '2026-11-20', 'previous'))->toBe(['previous', '2026-10-12', '2026-10-31'])
        ->and($compare('2026-08-23', '2026-11-20', 'month'))->toBe(['previous', '2026-05-25', '2026-08-22']);   // 90 días no caben en un mes

    // Corta en la misma hora que el dinero generado del Inicio.
    $period = Period::make('America/Bogota', '2026-11-01', '2026-11-20');
    [$from, $to] = MoneyGenerated::sameStretchLastMonth($this->ws);
    expect($period->compare?->from->equalTo($from))->toBeTrue()->and($period->compare?->to->equalTo($to))->toBeTrue();
});

it('lo que vendió un popup y los avisos del navegador también va por la fecha de pago', function () {
    $widget = sameUlid();
    $message = sameUlid();
    DB::table('messages')->insert(['id' => $message, 'workspace_id' => $this->ws->id, 'channel' => 'push', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow',
        'status' => 'sent', 'sent_at' => now(), 'created_at' => now()->subDays(50), 'updated_at' => now()]);
    // Hecho hace mes y medio y pagado este mes: es una venta de este mes.
    sameOrder($this, 70000, '2026-10-05 10:00', '2026-11-10 10:00', ['attributed_widget_id' => $widget, 'attributed_widget_variant' => 'a', 'attributed_message_id' => $message]);

    $now = CarbonImmutable::now();
    app(CurrentWorkspace::class)->run($this->ws, function () use ($widget, $now) {
        expect(app(WidgetStats::class)->summary($this->ws, [$widget], $now->subDays(30), $now)[$widget])->toMatchArray(['orders' => 1, 'revenue' => '70000.00'])
            ->and(PushStats::for($this->ws)['sales'])->toMatchArray(['count' => 1, 'amount' => '70000.00']);
    });
});
