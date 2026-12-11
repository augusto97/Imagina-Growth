<?php

require_once __DIR__.'/InsightsHelpers.php';

use App\Domain\Intelligence\Models\Insight;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Recomendaciones que resuelven (0.33.0, revisión de módulos R11): acciones de verdad en lugar de «Revisa X en
 * Analítica» y lo que vendió cada recomendación atendida.
 */

beforeEach(fn () => insightsSetUp($this));

/** Una recomendación abierta con la acción dada. */
function insightWithAction($test, array $action, string $detector = 'essential_flow_inactive'): Insight
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Insight::query()->create([
        'detector_key' => $detector, 'severity' => 'opportunity', 'title' => 'Prueba', 'facts' => [], 'recommended_action' => $action,
        'status' => 'new', 'fingerprint' => $detector.':'.Str::random(6), 'valid_until' => now()->addDays(7),
    ]));
}

function insightAct($test, Insight $insight)
{
    return $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/insights/{$insight->publicId()}/act")->assertOk();
}

it('#6 con «Avísame cuando llegue» ya prendido, abre el producto en el administrador de la tienda para reponerlo', function () {
    insightsProduct($this, '88', 'Vinilo Pintuco', 150000, ['stock_qty' => 5]);
    for ($i = 0; $i < 20; $i++) {
        insightsItem($this, insightsOrder($this, ['created_at' => now()->subDays($i + 1)]), '88', 'Vinilo Pintuco', 150000);
    }
    insightsRun($this, ['low_stock_stars']);
    $action = insightsOf($this)->firstWhere('detector_key', 'low_stock_stars')->recommended_action;
    expect($action['kind'])->toBe('url')
        ->and($action['label'])->toBe('Repón Vinilo Pintuco en tu tienda')
        ->and($action['url'])->toBe(rtrim($this->site->url, '/').'/wp-admin/post.php?post=88&action=edit')
        ->and($action['also'])->toBe(['label' => 'Ver los productos', 'to' => 'analitica/productos']);
});

it('#5 propone crear en la tienda lo que más buscan, con el nombre ya escrito', function () {
    $events = [];
    for ($k = 0; $k < 6; $k++) {
        $events[] = insightsEvent($this, 'search.performed', $this->now->subDays(1 + $k), ['query' => 'Vinilo Azul', 'results_count' => 0]);
    }
    insightsCh('events', $events);
    insightsRun($this, ['search_no_results']);
    $action = insightsOf($this)->firstWhere('detector_key', 'search_no_results')->recommended_action;
    expect($action['kind'])->toBe('url')->and($action['label'])->toBe('Crea «vinilo azul» en tu tienda')
        ->and($action['url'])->toBe(rtrim($this->site->url, '/').'/wp-admin/post-new.php?post_type=product&post_title=vinilo%20azul')
        ->and($action['also']['to'])->toBe('analitica/busquedas');
});

it('#13 crea el grupo de la ciudad con un clic y lleva a él', function () {
    $rows = [];
    for ($k = 0; $k < 600; $k++) {
        $rows[] = insightsSession($this, $this->now->subDays(1 + $k % 25), $k % 20 === 0, ['city' => 'Bogotá']);
    }
    for ($k = 0; $k < 400; $k++) {
        $rows[] = insightsSession($this, $this->now->subDays(1 + $k % 25), $k % 200 === 0, ['city' => 'Cali']);
    }
    insightsCh('sessions', $rows);
    insightsOrder($this, ['total_ws' => 150000]);
    insightsRun($this, ['city_potential']);
    $insight = insightsOf($this)->firstWhere('detector_key', 'city_potential');
    expect($insight->recommended_action['kind'])->toBe('create_segment')
        ->and($insight->recommended_action['label'])->toBe('Crea el grupo de Cali para mandarle una oferta');

    $res = insightAct($this, $insight);
    expect($res->json('result'))->toBe('segment_created')->and($res->json('to'))->toStartWith('segmentos/sg_')
        ->and($res->json('insight.status'))->toBe('actioned')->and($res->json('insight.done.result'))->toBe('segment_created')
        // Lo que creó no sale con sus IDs internos.
        ->and($res->json('insight.action'))->not->toHaveKey('done');
    $segment = app(CurrentWorkspace::class)->run($this->ws, fn () => Segment::query()->where('name', 'Personas de Cali')->firstOrFail());
    expect($segment->definition['conditions'][0])->toMatchArray(['type' => 'attribute', 'field' => 'city', 'operator' => 'in', 'value' => ['Cali']]);
});

it('#12 el grupo de quienes vieron el producto de entrada pasa la validación de los grupos', function () {
    $insight = insightWithAction($this, [
        'label' => 'x', 'to' => 'segmentos', 'kind' => 'create_segment',
        'payload' => ['name' => 'Vieron Kit y no han comprado', 'definition' => ['op' => 'and', 'conditions' => [
            ['type' => 'event', 'event' => 'product.viewed', 'filters' => [['prop' => 'product_id', 'operator' => 'eq', 'value' => 'A']],
                'operator' => 'count_gte', 'value' => 1, 'window' => ['kind' => 'last_days', 'days' => 90]],
            ['type' => 'purchase', 'field' => 'orders_count', 'operator' => 'eq', 'value' => 0],
        ]]],
    ], 'entry_product');
    expect(insightAct($this, $insight)->json('result'))->toBe('segment_created');
});

it('#18 baja el límite de mensajes de promoción por semana y nunca lo sube', function () {
    $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->settings, ['frequency' => ['marketing_per_week' => 6]])])->save();
    $insight = insightWithAction($this, ['label' => 'x', 'to' => 'campanas', 'kind' => 'limit_frequency', 'payload' => ['marketing_per_week' => 3]], 'fatigue');
    expect(insightAct($this, $insight)->json('result'))->toBe('frequency_limited')
        ->and($this->ws->refresh()->setting('frequency.marketing_per_week'))->toBe(3)
        ->and(DB::table('audit_logs')->where('action', 'workspace.frequency_limited')->exists())->toBeTrue();

    $again = insightWithAction($this, ['label' => 'x', 'to' => 'campanas', 'kind' => 'limit_frequency', 'payload' => ['marketing_per_week' => 5]], 'fatigue');
    expect(insightAct($this, $again)->json('result'))->toBe('frequency_already')
        ->and($this->ws->refresh()->setting('frequency.marketing_per_week'))->toBe(3);
});

it('una estrategia a la que le falta un paso lleva a ella sin marcar la recomendación', function () {
    // «Lleva a tus mejores clientes a tus anuncios» necesita un destino de anuncios conectado.
    $insight = insightWithAction($this, ['label' => 'x', 'to' => 'estrategias/ads_audiences', 'kind' => 'activate_strategy', 'payload' => ['strategy_key' => 'ads_audiences']], 'channel_ltv');
    $res = insightAct($this, $insight);
    expect($res->json('result'))->toBe('strategy_needs_setup')->and($res->json('to'))->toBe('estrategias/ads_audiences')
        ->and($insight->refresh()->status)->toBe('new');
});

it('prender una estrategia desde una recomendación pide los mismos permisos que en su pantalla', function () {
    // «Que tus anuncios aprendan de tus ventas reales» la prende el dueño o un administrador (manageWorkspace).
    $insight = insightWithAction($this, ['label' => 'x', 'to' => 'estrategias/ads_conversions', 'kind' => 'activate_strategy', 'payload' => ['strategy_key' => 'ads_conversions']], 'channel_ltv');
    $marketer = $this->addMember($this->ws, WorkspaceRole::Marketing, twoFactor: true);
    $this->actingAs($marketer)->postJson("/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}/act")->assertForbidden();
    expect($insight->refresh()->status)->toBe('new');
});

it('dice lo que vendió cada recomendación atendida, solo desde que se atendió y sin contar dos veces', function () {
    $insight = insightWithAction($this, ['label' => 'Activa', 'to' => 'flujos?tab=biblioteca', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart']]);
    $this->travel(-2)->days();
    insightAct($this, $insight);
    $this->travelBack();
    $flowId = (string) DB::table('flows')->where('workspace_id', $this->ws->id)->where('template_key', 'abandoned_cart')->value('id');
    $insight->refresh();
    expect($insight->recommended_action['done']['refs']['flows'])->toBe([$flowId]);

    // Una venta del flujo antes de atenderla no cuenta; dos después, sí; una cancelada, no.
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 90000, 'paid_at' => now()->subDays(5), 'created_at' => now()->subDays(5)]);
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 120000, 'paid_at' => now()->subDay(), 'created_at' => now()->subDay()]);
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 80000, 'paid_at' => now()->subHours(3), 'created_at' => now()->subHours(3)]);
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 50000, 'status' => 'cancelled', 'paid_at' => now()->subHours(2), 'created_at' => now()->subHours(2)]);

    // Otra recomendación que llevó al mismo flujo (ya en borrador) no lo cuenta dos veces en el total del mes.
    $twin = insightWithAction($this, ['label' => 'Activa', 'to' => 'flujos?tab=biblioteca', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart']], 'cart_abandonment_products');
    insightAct($this, $twin);
    // Un enlace no se mide en ventas.
    insightAct($this, insightWithAction($this, ['label' => 'Ver', 'to' => 'analitica/canales'], 'channel_ltv'));

    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights?status=actioned")->assertOk();
    $rows = collect($res->json('data'))->keyBy('id');
    expect($rows[$insight->publicId()]['outcome'])->toMatchArray(['revenue' => '200000.00', 'orders' => 2])
        ->and($rows->firstWhere('detector', 'channel_ltv')['outcome'])->toBeNull()
        ->and($res->json('meta.actioned_sales'))->toMatchArray(['revenue' => '200000.00', 'orders' => 2]);
    expect($rows[$twin->publicId()]['done']['result'])->toBeIn(['exists', 'already_active']);

    $one = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}")->assertOk();
    expect($one->json('outcome.revenue'))->toBe('200000.00');
});

it('un flujo que ya estaba activo no cuenta como lo que hizo la recomendación', function () {
    $first = insightWithAction($this, ['label' => 'Activa', 'to' => 'flujos', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart']]);
    insightAct($this, $first);
    DB::table('flows')->where('workspace_id', $this->ws->id)->where('template_key', 'abandoned_cart')->update(['status' => 'active']);
    $second = insightWithAction($this, ['label' => 'Activa', 'to' => 'flujos', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart']], 'cart_abandonment_products');
    expect(insightAct($this, $second)->json('result'))->toBe('already_active')
        ->and($second->refresh()->recommended_action['done']['refs'])->toBe([]);
});
