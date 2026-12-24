<?php

require_once __DIR__.'/InsightsHelpers.php';

use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Insights\Queries\TopInsights;
use App\Domain\Intelligence\Insights\Stats;
use App\Domain\Intelligence\Insights\Support\Impact;
use App\Domain\Intelligence\Insights\Support\Term;
use App\Domain\Intelligence\Jobs\ProcessImportedHistory;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(fn () => insightsSetUp($this));

function insightsAtRisk($test, int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        insightsContact($test, ['rfm_segment' => 'at_risk', 'revenue_total_ws' => 500000, 'aov_ws' => 100000]);
    }
}

it('la prueba z de proporciones detecta caídas reales', function () {
    expect(Stats::proportionDrop(300, 1000, 150, 1000)['p'])->toBeLessThan(0.001)
        ->and(Stats::proportionDrop(30, 100, 28, 100)['p'])->toBeGreaterThan(0.05)
        ->and(Stats::normalCdf(1.96))->toEqualWithDelta(0.975, 0.0005);
});

it('escribe la fórmula del impacto con sus supuestos en español', function () {
    $impact = Impact::of(new Term('clientes', 37, 'count'), new Term('de reactivación de referencia', 0.18, 'rate', 'reactivation_rate'), new Term('de ticket', 185000, 'money'));
    expect($impact->total())->toBe(1232100.0)
        ->and($impact->text('COP'))->toBe('37 clientes × 18 % de reactivación de referencia × $185.000 de ticket = $1.232.100')
        ->and($impact->with(['reactivation_rate' => 0.1])->total())->toBe(684500.0)
        ->and(Impact::fromArray($impact->toArray())->total())->toBe(1232100.0);
});

it('#1 detecta la caída de conversión del checkout y la cruza con un cambio del sitio', function () {
    $rows = [];
    $start = $this->now->startOfDay();
    for ($i = 0; $i < 400; $i++) {   // base: 4 semanas, 50 % compra
        $rows[] = insightsSession($this, $start->subDays(8 + $i % 27)->addHours(10), $i % 2 === 0, ['device_type' => $i % 3 === 0 ? 'desktop' : 'mobile', 'added_to_cart' => 1, 'started_checkout' => 1]);
    }
    for ($i = 0; $i < 120; $i++) {   // última semana: 20 % compra
        $rows[] = insightsSession($this, $start->subDays(1 + $i % 6)->addHours(10), $i % 5 === 0, ['device_type' => $i % 3 === 0 ? 'desktop' : 'mobile', 'added_to_cart' => 1, 'started_checkout' => 1]);
    }
    insightsCh('sessions', $rows);
    insightsCh('events', [insightsEvent($this, 'site.changed', $start->subDays(6), ['change' => 'plugin_updated', 'name' => 'woo-pagos', 'to_version' => '3.1.0'], ['source_type' => 'server'])]);
    insightsOrder($this, ['total_ws' => 200000]);

    insightsRun($this, ['conversion_drop']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'conversion_drop');
    expect($insight)->not->toBeNull()
        ->and($insight->facts['p_value'])->toBeLessThan(0.05)
        ->and($insight->facts['relative_drop'])->toBeGreaterThan(0.15)
        ->and($insight->facts['site_changes'][0]['changed'])->toBe('woo-pagos')
        ->and($insight->title)->toContain('woo-pagos')
        ->and((float) $insight->estimated_impact_ws)->toBeGreaterThan(0)
        ->and($insight->impact_assumptions['formula']['terms'][0]['unit'])->toBe('count');
});

it('#2 detecta un método de pago que deja pedidos sin pagar, con el supuesto de recuperación editable', function () {
    for ($i = 0; $i < 60; $i++) {   // base: 90 % pagados
        insightsOrder($this, ['payment_method_id' => 'pse', 'payment_method_title' => 'PSE', 'is_paid' => $i % 10 !== 0, 'status' => $i % 10 !== 0 ? 'completed' : 'failed', 'created_at' => now()->subDays(40 + $i)]);
    }
    for ($i = 0; $i < 30; $i++) {   // reciente: 60 % sin pagar
        insightsOrder($this, ['payment_method_id' => 'pse', 'payment_method_title' => 'PSE', 'is_paid' => $i % 5 < 2, 'status' => $i % 5 < 2 ? 'completed' : 'pending', 'created_at' => now()->subDays(3 + $i % 12)]);
    }
    insightsRun($this, ['payment_method']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'payment_method');
    expect($insight)->not->toBeNull()->and($insight->facts['payment_method'])->toBe('pse')->and($insight->severity)->toBe('critical')
        ->and($insight->facts['payment_recovery_rate'])->toBe(0.3)
        // E19: lleva a los ajustes de pago de WooCommerce del sitio, en ese método (no al embudo).
        ->and($insight->recommended_action)->not->toHaveKey('to')
        ->and($insight->recommended_action['url'])->toBe(rtrim((string) $this->site->url, '/').'/wp-admin/admin.php?page=wc-settings&tab=checkout&section=pse');
});

it('#2 sin un método con fallas de más no dice nada', function () {
    for ($i = 0; $i < 90; $i++) {
        insightsOrder($this, ['payment_method_id' => 'pse', 'is_paid' => $i % 10 !== 0, 'status' => 'completed', 'created_at' => now()->subDays(3 + $i)]);
    }
    insightsRun($this, ['payment_method']);
    expect(insightsOf($this)->where('detector_key', 'payment_method'))->toHaveCount(0);
});

it('#6 avisa de productos estrella con menos de 14 días de inventario', function () {
    insightsProduct($this, '88', 'Vinilo Pintuco', 150000, ['stock_qty' => 5]);
    for ($i = 0; $i < 20; $i++) {
        insightsItem($this, insightsOrder($this, ['created_at' => now()->subDays($i + 1)]), '88', 'Vinilo Pintuco', 150000);
    }
    insightsRun($this, ['low_stock_stars']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'low_stock_stars');
    expect($insight)->not->toBeNull()->and($insight->facts['products'][0]['days_left'])->toBeLessThan(14);
});

it('#8 y la regla de 30 días: un descartado no vuelve salvo que empeore más de 50 %', function () {
    insightsAtRisk($this, 10);
    insightsRun($this, ['valuable_at_risk']);
    $first = insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk');
    expect((float) $first->estimated_impact_ws)->toEqualWithDelta(180000.0, 0.01);

    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/insights/{$first->publicId()}", ['status' => 'dismissed'])->assertOk();
    insightsRun($this, ['valuable_at_risk']);
    expect(insightsOf($this)->where('detector_key', 'valuable_at_risk')->count())->toBe(1);

    insightsAtRisk($this, 10);   // el doble de clientes en riesgo: empeora > 50 %
    insightsRun($this, ['valuable_at_risk']);
    expect(insightsOf($this)->where('detector_key', 'valuable_at_risk')->where('status', 'new')->count())->toBe(1);
});

it('#20 detecta el desfase de datos con la conciliación del sitio', function () {
    insightsOrder($this, ['status' => 'completed', 'created_at' => now()->subDays(10)]);
    $this->site->forceFill(['backfill_state' => ['status' => 'completed', 'from' => now()->subYear()->toDateString(), 'reconciliation' => [
        'currency' => 'COP', 'generated_at' => now()->toIso8601String(), 'orders_by_status' => ['completed' => ['count' => 50, 'total' => '5000000.00']]]]])->save();
    insightsRun($this, ['data_drift']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'data_drift');
    expect($insight)->not->toBeNull()->and($insight->severity)->toBe('critical')->and($insight->facts['hub_count'])->toBe(1)->and($insight->facts['magnitude'])->toBeGreaterThan(0.9);
});

it('el supuesto editado recalcula al instante el impacto, la fórmula y el hecho; null vuelve al valor por defecto', function () {
    insightsAtRisk($this, 10);
    insightsRun($this, ['valuable_at_risk']);
    $url = "/api/w/{$this->ws->publicId()}/insights";
    $list = $this->actingAs($this->owner)->getJson($url)->assertOk()->json('data');
    expect($list[0]['formula']['text'])->toBe('10 clientes × 18 % de reactivación de referencia × $100.000 de ticket = $180.000')
        ->and($list[0]['category'])->toBe('customers')->and($list[0]['number'])->toBe(8);

    $res = $this->actingAs($this->owner)->putJson("{$url}/assumptions/reactivation_rate", ['value' => 0.1])->assertOk();
    expect($res->json('updated'))->toBe(1)->and(collect($res->json('assumptions'))->firstWhere('key', 'reactivation_rate')['edited'])->toBeTrue();
    $one = $this->actingAs($this->owner)->getJson("{$url}/{$list[0]['id']}")->assertOk();
    expect((float) $one->json('impact'))->toBe(100000.0)->and($one->json('formula.text'))->toContain('10 % de reactivación')
        ->and($one->json('facts.reactivation_rate'))->toEqual(0.1);

    // La próxima corrida usa el valor editado; null lo devuelve al de config.
    insightsRun($this, ['valuable_at_risk']);
    expect((float) insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk')->estimated_impact_ws)->toBe(100000.0);
    $this->actingAs($this->owner)->putJson("{$url}/assumptions/reactivation_rate", ['value' => null])->assertOk();
    expect((float) insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk')->estimated_impact_ws)->toBe(180000.0);

    $this->actingAs($this->owner)->putJson("{$url}/assumptions/reactivation_rate", ['value' => 5])->assertUnprocessable();
    $this->actingAs($this->owner)->putJson("{$url}/assumptions/inventado", ['value' => 0.1])->assertNotFound();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->putJson("{$url}/assumptions/reactivation_rate", ['value' => 0.2])->assertForbidden();
});

it('«Hacer ahora»: crea la campaña con el segmento ya elegido y marca el hallazgo como atendido', function () {
    insightsChannel($this, 'email', 'smtp');
    insightsAtRisk($this, 10);
    insightsRun($this, ['valuable_at_risk']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk');
    $url = "/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}/act";
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson($url)->assertForbidden();

    $res = $this->actingAs($this->owner)->postJson($url)->assertOk();
    expect($res->json('result'))->toBe('campaign_created')->and($res->json('to'))->toStartWith('campanas/cmp_')->and($res->json('insight.status'))->toBe('actioned');
    $campaign = DB::table('campaigns')->where('workspace_id', $this->ws->id)->first();
    $segments = DB::table('segments')->where('workspace_id', $this->ws->id)->whereIn('system_key', ['rfm_at_risk', 'rfm_cant_lose'])->pluck('id', 'system_key');
    // A los dos grupos que suma la cifra de la recomendación (0.89.0): solo con el primero, los que más han comprado se quedaban por fuera.
    expect(json_decode($campaign->audience, true)['segments_include'])->toBe([PrefixedId::encode('sg', $segments['rfm_at_risk']), PrefixedId::encode('sg', $segments['rfm_cant_lose'])])
        ->and(DB::table('audit_logs')->where('action', 'insight.actioned')->exists())->toBeTrue();
});

it('«Hacer ahora»: la campaña de recuperación sale por un canal que el negocio sí tiene (0.84.0)', function () {
    insightsAtRisk($this, 10);
    $act = function (): array {
        $id = insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk')->publicId();

        return $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/insights/{$id}/act")->assertOk()->json();
    };

    // Sin ningún canal: la recomendación lo dice, el botón lleva a conectarlo y no crea una campaña que no podría salir.
    insightsRun($this, ['valuable_at_risk']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk');
    expect($insight->recommended_action)->toMatchArray(['label' => 'Conectar WhatsApp o un correo', 'to' => 'conexiones?tarjeta=whatsapp'])
        ->and($insight->recommended_action)->not->toHaveKey('kind');

    // Con solo WhatsApp, por WhatsApp; antes salía por correo aunque no hubiera uno conectado.
    $whatsapp = insightsChannel($this, 'whatsapp', 'meta_cloud');
    insightsRun($this, ['valuable_at_risk']);
    expect($act()['result'])->toBe('campaign_created')
        ->and(DB::table('campaigns')->where('workspace_id', $this->ws->id)->pluck('channel')->all())->toBe(['whatsapp']);

    // Se desconectó después de la revisión de la noche: lleva a conectarlo y la recomendación sigue abierta.
    DB::table('insights')->where('workspace_id', $this->ws->id)->update(['status' => 'new', 'dismissed_at' => null]);
    $whatsapp->forceFill(['status' => 'disconnected'])->save();
    $res = $act();
    expect($res['result'])->toBe('channel_missing')->and($res['to'])->toBe('conexiones?tarjeta=whatsapp')
        ->and($res['insight']['status'])->toBe('new')
        ->and(DB::table('campaigns')->where('workspace_id', $this->ws->id)->count())->toBe(1);
});

it('«Hacer ahora»: activa el flujo de carrito abandonado de la biblioteca', function () {
    for ($i = 0; $i < 8; $i++) {
        DB::table('carts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => Str::random(20),
            'status' => 'abandoned', 'subtotal' => 200000, 'subtotal_ws' => 200000, 'currency' => 'COP', 'items_count' => 1, 'abandoned_at' => now()->subDays(2),
            'last_activity_at' => now()->subDays(2), 'created_at' => now()->subDays(2), 'updated_at' => now()]);
    }
    insightsRun($this, ['essential_flow_inactive']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'essential_flow_inactive');
    expect((float) $insight->estimated_impact_ws)->toBe(80000.0);   // 8 × 5 % × $200.000

    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}/act")->assertOk();
    expect($res->json('to'))->toStartWith('flujos/fl_')->and($res->json('result'))->toBe('flow_draft');
    expect(DB::table('flows')->where('workspace_id', $this->ws->id)->where('template_key', 'abandoned_cart')->exists())->toBeTrue();

    // Sin un canal conectado quedó en borrador: la recomendación sigue abierta y otro clic lleva al mismo borrador (0.84.0).
    $again = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}/act")->assertOk();
    expect($again->json('result'))->toBe('flow_off')->and($again->json('to'))->toBe($res->json('to'))
        ->and($again->json('insight.status'))->toBeIn(['new', 'seen']);
});

it('los semanales corren la noche antes del informe del lunes o si nunca corrieron; la vigencia vencida expira el hallazgo', function () {
    $tuesday = CarbonImmutable::parse('2026-11-17 03:00', $this->ws->timezone);
    insightsRun($this, null, $tuesday, false);
    $runs = InsightEngine::runs($this->ws);
    expect($runs['concentration']['status'])->toBe('ok')->and($runs['slow_pages']['status'])->toBe('skipped')
        ->and($runs['slow_pages']['reason'])->toContain('Web Vitals')->and($runs['leads_unanswered']['status'])->toBe('ok');

    // Un día después (miércoles) los semanales no corren otra vez.
    $at = $runs['concentration']['at'];
    insightsRun($this, null, $tuesday->addDay(), false);
    expect(InsightEngine::runs($this->ws)['concentration']['at'])->toBe($at);

    // La revisión del domingo a las 21:30 es la última antes del informe del lunes a las 7:00: ahí corren, no el lunes por
    // la noche (0.84.0, R12: el informe llevaba las de hacía casi siete días).
    $sunday = CarbonImmutable::parse('2026-11-22 21:30', $this->ws->timezone);
    insightsRun($this, null, $sunday, false);
    expect(InsightEngine::runs($this->ws)['concentration']['at'])->toBe($sunday->toIso8601String());
    insightsRun($this, null, $sunday->addDay(), false);
    expect(InsightEngine::runs($this->ws)['concentration']['at'])->toBe($sunday->toIso8601String());
    // En un país donde esa revisión cae la madrugada del lunes, también antes del informe.
    $this->ws->forceFill(['timezone' => 'Europe/Madrid'])->save();
    $dawn = CarbonImmutable::parse('2026-11-30 03:30', 'Europe/Madrid');
    insightsRun($this, null, $dawn, false);
    expect(InsightEngine::runs($this->ws)['concentration']['at'])->toBe($dawn->toIso8601String());

    insightsAtRisk($this, 10);
    insightsRun($this, ['valuable_at_risk'], $tuesday);
    $insight = insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk');
    expect($insight->valid_until->toDateString())->toBe($tuesday->addDays(7)->utc()->toDateString());
    insightsRun($this, ['payment_method'], $tuesday->addDays(8));
    expect($insight->refresh()->status)->toBe('expired');
});

it('expone los hallazgos por API con filtros, resumen, ajustes y permisos', function () {
    insightsAtRisk($this, 6);
    insightsRun($this, ['valuable_at_risk']);
    $url = "/api/w/{$this->ws->publicId()}/insights";
    $res = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($res->json('data'))->toHaveCount(1)->and($res->json('meta.open'))->toBe(1)->and($res->json('meta.impact_open'))->toEqual(108000)
        ->and($res->json('meta.by_category.customers'))->toBe(1);
    expect($this->actingAs($this->owner)->getJson("{$url}?category=sales")->json('data'))->toHaveCount(0)
        ->and($this->actingAs($this->owner)->getJson("{$url}?severity=opportunity")->json('data'))->toHaveCount(1);
    $id = $res->json('data.0.id');
    $this->actingAs($this->owner)->getJson("{$url}/{$id}")->assertOk()->assertJsonPath('status', 'seen');
    $settings = $this->actingAs($this->owner)->getJson("{$url}/settings")->assertOk();
    expect($settings->json('detectors'))->toHaveCount(29)->and(collect($settings->json('detectors'))->where('enabled', false)->pluck('number')->all())->toBe([])
        ->and(collect($settings->json('assumptions'))->pluck('key'))->toContain('cart_recovery_rate');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($url)->assertOk();
    $this->actingAs($viewer)->patchJson("{$url}/{$id}", ['status' => 'dismissed'])->assertForbidden();
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->patchJson("{$url}/{$id}", ['status' => 'actioned'])->assertOk()->assertJsonPath('status', 'actioned');
    expect(DB::table('audit_logs')->where('action', 'insight.actioned')->exists())->toBeTrue()
        ->and($this->actingAs($this->owner)->getJson($url)->json('meta.actioned_month'))->toBe(1);
});

it('pospone una recomendación los días elegidos: no sale en las abiertas, sigue al día y vuelve sola', function () {
    insightsAtRisk($this, 6);
    insightsRun($this, ['valuable_at_risk']);
    $url = "/api/w/{$this->ws->publicId()}/insights";
    $id = $this->actingAs($this->owner)->getJson($url)->json('data.0.id');

    $this->actingAs($this->owner)->patchJson("{$url}/{$id}", ['status' => 'snoozed'])->assertUnprocessable();
    $this->actingAs($this->owner)->patchJson("{$url}/{$id}", ['status' => 'snoozed', 'days' => 5])->assertUnprocessable();
    $this->actingAs($this->owner)->patchJson("{$url}/{$id}", ['status' => 'snoozed', 'days' => 7])->assertOk()
        ->assertJsonPath('status', 'snoozed')->assertJsonPath('snoozed_until', fn ($v) => is_string($v));
    $open = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($open->json('data'))->toHaveCount(0)->and($open->json('meta.open'))->toBe(0)->and($open->json('meta.snoozed'))->toBe(1)
        ->and($this->actingAs($this->owner)->getJson("{$url}?status=snoozed")->json('data.0.id'))->toBe($id)
        ->and(DB::table('audit_logs')->where('action', 'insight.snoozed')->exists())->toBeTrue();

    // El detector la vuelve a encontrar: se actualizan sus cifras, pero sigue pospuesta (no nace otra).
    insightsRun($this, ['valuable_at_risk']);
    expect(insightsOf($this)->where('detector_key', 'valuable_at_risk'))->toHaveCount(1)
        ->and(insightsOf($this)->firstWhere('detector_key', 'valuable_at_risk')->status)->toBe('snoozed');

    // Pasada la fecha, vuelve a abierta al leer la lista.
    $this->travel(8)->days();
    $back = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($back->json('data.0.id'))->toBe($id)->and($back->json('data.0.status'))->toBe('seen')->and($back->json('data.0.snoozed_until'))->toBeNull();
});

it('TopInsights da los hechos para el analista: por impacto, sin datos personales', function () {
    insightsAtRisk($this, 10);
    insightsRun($this, ['valuable_at_risk']);
    app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->create(['detector_key' => 'search_no_results', 'fingerprint' => 'search_no_results:queries',
        'severity' => 'warning', 'title' => 'Buscan ana@ejemplo.com', 'facts' => ['queries' => [['query' => 'llamar 300 123 4567', 'searches' => 9]]],
        'estimated_impact_ws' => '500000', 'status' => 'new']));
    $facts = TopInsights::facts($this->ws->fresh());
    expect($facts)->toHaveCount(2)->and($facts[0]['detector'])->toBe('search_no_results')->and($facts[0]['impact'])->toBe(500000.0)
        ->and($facts[0]['title'])->toBe('Buscan [correo]')->and($facts[0]['facts']['queries'][0]['query'])->toBe('llamar [teléfono]')
        ->and($facts[1]['impact_formula'])->toBe('10 clientes × 18 % de reactivación de referencia × $100.000 de ticket = $180.000')
        ->and($facts[1]['category'])->toBe('customers');
});

it('aislamiento: los hallazgos y los supuestos de otro espacio de trabajo no se ven', function () {
    insightsAtRisk($this, 10);
    insightsRun($this, ['valuable_at_risk']);
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/insights/assumptions/reactivation_rate", ['value' => 0.3])->assertOk();
    $other = $this->userWith2fa();
    $ws2 = $this->workspaceFor($other);
    $res = $this->actingAs($other)->getJson("/api/w/{$ws2->publicId()}/insights")->assertOk();
    expect($res->json('data'))->toHaveCount(0)->and(TopInsights::facts($ws2))->toBe([]);
    $settings = $this->actingAs($other)->getJson("/api/w/{$ws2->publicId()}/insights/settings")->assertOk();
    expect(collect($settings->json('assumptions'))->firstWhere('key', 'reactivation_rate')['value'])->toEqual(0.18);
    $id = insightsOf($this)->first()->publicId();
    $this->actingAs($other)->getJson("/api/w/{$ws2->publicId()}/insights/{$id}")->assertNotFound();
    $this->actingAs($other)->postJson("/api/w/{$ws2->publicId()}/insights/{$id}/act")->assertNotFound();
});

it('al terminar la importación se revisa todo otra vez, también lo semanal (0.84.0, R12)', function () {
    $wednesday = CarbonImmutable::parse('2026-11-18 10:00', $this->ws->timezone);
    $this->travelTo($wednesday);
    // El día que se conectó el sitio, sin pedidos todavía.
    insightsRun($this, null, $wednesday, false);
    $before = InsightEngine::runs($this->ws)['concentration']['at'];

    $this->travelTo($wednesday->addHours(3));
    ProcessImportedHistory::dispatchSync($this->ws->id);
    expect(InsightEngine::runs($this->ws)['concentration']['at'])->not->toBe($before)
        ->and(InsightEngine::runs($this->ws)['search_no_results']['at'])->toStartWith('2026-11-18T13:00');
});

it('sin ventas para calcularlo no dice «$0 en juego» (0.84.0, R12)', function () {
    $events = array_map(fn (int $k) => insightsEvent($this, 'search.performed', $this->now->subDays(1 + $k), ['query' => 'vinilo', 'results_count' => 0]), range(0, 5));
    insightsCh('events', $events);
    insightsRun($this, ['search_no_results']);
    // Todavía no hay visitas ni pedidos: «6 búsquedas × 0 % × 25 % × $0 = $0» no dice nada.
    $insight = insightsOf($this)->sole();
    expect($insight->estimated_impact_ws)->toBeNull()->and($insight->impact_assumptions['formula'])->toBeNull();
    $row = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights")->assertOk()->json('data.0');
    expect($row['impact'])->toBeNull()->and($row['formula'])->toBeNull();

    // Las que ya estaban guardadas con «$0» también dejan de decirlo (migración).
    $insight->forceFill(['estimated_impact_ws' => '0.00', 'impact_assumptions' => ['formula' => ['terms' => [], 'total' => 0], 'notes' => ['Crea el producto']]])->save();
    (require database_path('migrations/2027_11_09_840201_clear_zero_insight_impacts.php'))->up();
    expect($insight->refresh()->estimated_impact_ws)->toBeNull()->and($insight->impact_assumptions)->toEqual(['formula' => null, 'notes' => ['Crea el producto']]);
});
