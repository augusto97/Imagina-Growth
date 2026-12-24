<?php

require_once __DIR__.'/InsightsHelpers.php';

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Home\Queries\HomeOverview;
use App\Domain\Intelligence\Insights\Queries\TopInsights;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Segments\Models\Segment;
use App\Domain\Strategies\Actions\ActivateStrategy;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Arr;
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

/** Un correo conectado: con él, una automatización de la biblioteca se puede prender. */
function insightEmailChannel($test): void
{
    DB::table('channel_accounts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'channel' => 'email', 'provider' => 'ses',
        'display_name' => 'Correo', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);
}

/** La recomendación de activar «Carrito abandonado» (#15), abierta. */
function insightCartFlow($test, string $detector = 'essential_flow_inactive', array $attrs = []): Insight
{
    $insight = insightWithAction($test, ['label' => 'Activa', 'to' => 'flujos?tab=biblioteca', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'abandoned_cart']], $detector);
    if ($attrs !== []) {
        $insight->forceFill($attrs)->save();
    }

    return $insight;
}

/** @return list<string> los ID públicos de las abiertas, como las ve la lista de Recomendaciones */
function insightsOpenIds($test): array
{
    return array_column($test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/insights")->assertOk()->json('data'), 'id');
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

it('sin un canal conectado, la automatización queda en borrador y la recomendación sigue abierta hasta que se prenda', function () {
    $insight = insightCartFlow($this);
    $res = insightAct($this, $insight);
    expect($res->json('result'))->toBe('flow_draft')->and($res->json('to'))->toStartWith('flujos/fl_')
        ->and($res->json('insight.status'))->not->toBe('actioned')
        ->and($insight->refresh()->status)->toBe('new')->and($insight->dismissed_at)->toBeNull()
        ->and(insightsOpenIds($this))->toBe([$insight->publicId()])
        ->and(DB::table('audit_logs')->where('action', 'insight.actioned')->exists())->toBeFalse();

    // Otro clic lleva a la misma, sin crear otra ni cerrarla.
    expect(insightAct($this, $insight)->json('result'))->toBe('flow_off')
        ->and(DB::table('flows')->where('workspace_id', $this->ws->id)->count())->toBe(1)
        ->and($insight->refresh()->status)->toBe('new');

    // La persona conecta su correo y la prende desde la automatización: queda atendida, con lo que venda desde ahí.
    insightEmailChannel($this);
    $flow = app(CurrentWorkspace::class)->run($this->ws, function () {
        Flow::query()->where('template_key', 'abandoned_cart')->update(['status' => Flow::ARCHIVED]);

        return app(CreateFlowFromLibrary::class)->handle('abandoned_cart', true, $this->owner->id)['flow'];
    });
    expect($flow->status)->toBe(Flow::ACTIVE)->and(insightsOpenIds($this))->toBe([]);
    $insight->refresh();
    expect($insight->status)->toBe('actioned')->and($insight->recommended_action['done'])->toMatchArray(['result' => 'turned_on', 'refs' => ['flows' => [$flow->id]]]);
});

it('una automatización en pausa no se prende sola: lleva a ella y la recomendación sigue abierta', function () {
    insightEmailChannel($this);
    $flow = app(CurrentWorkspace::class)->run($this->ws, function () {
        $flow = app(CreateFlowFromLibrary::class)->handle('abandoned_cart', true, $this->owner->id)['flow'];

        return app(ChangeFlowStatus::class)->handle($flow, Flow::PAUSED);
    });
    $this->travel(1)->days();
    $insight = insightCartFlow($this);
    $res = insightAct($this, $insight);
    expect($res->json('result'))->toBe('flow_off')->and($res->json('to'))->toBe('flujos/'.$flow->publicId())
        ->and($flow->refresh()->status)->toBe(Flow::PAUSED)->and($insight->refresh()->status)->toBe('new');

    // Al reanudarla desde su pantalla queda atendida; mide desde ahora, no desde la primera vez que se prendió.
    $this->travel(3)->days();
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(ChangeFlowStatus::class)->handle($flow, Flow::ACTIVE));
    expect(insightsOpenIds($this))->toBe([]);
    $insight->refresh();
    expect($insight->status)->toBe('actioned')->and($insight->recommended_action['done']['refs'])->toBe(['flows' => [$flow->id]])
        ->and(now()->parse($insight->recommended_action['done']['at'])->diffInHours(now(), true))->toBeLessThan(1);
});

it('la que espera que Meta apruebe sus textos queda atendida: se prende sola', function () {
    $insight = insightCartFlow($this);
    insightAct($this, $insight);
    DB::table('flows')->where('workspace_id', $this->ws->id)->update(['waiting_since' => now()]);
    expect(insightAct($this, $insight)->json('result'))->toBe('flow_waiting')->and($insight->refresh()->status)->toBe('actioned');
});

it('prender la automatización o la estrategia por su cuenta cierra la recomendación en todas las pantallas', function () {
    insightEmailChannel($this);
    DB::table('sites')->where('id', $this->site->id)->update(['backfill_state' => json_encode(['status' => 'completed', 'entities' => []])]);
    $cart = insightCartFlow($this);
    $second = insightWithAction($this, ['label' => 'Activa', 'to' => 'flujos?tab=biblioteca', 'kind' => 'activate_flow', 'payload' => ['library_key' => 'second_purchase']], 'first_purchase_stalled');
    $other = insightWithAction($this, ['label' => 'Ver', 'to' => 'analitica/canales'], 'channel_ltv');
    $later = insightCartFlow($this, 'cart_abandonment_products', ['status' => 'snoozed', 'snoozed_until' => now()->addDays(3)]);
    expect(insightsOpenIds($this))->toHaveCount(3);

    $this->travel(1)->hours();
    $activated = now();
    app(CurrentWorkspace::class)->run($this->ws, function () {
        app(CreateFlowFromLibrary::class)->handle('abandoned_cart', true, $this->owner->id);
        app(ActivateStrategy::class)->handle($this->ws, 'second_purchase', [], $this->owner->id);
    });
    $this->travel(5)->hours();

    // Cada pantalla y cada informe las lee igual, sin pasar antes por Recomendaciones.
    $url = "/api/w/{$this->ws->publicId()}";
    $top = array_column(TopInsights::facts($this->ws->fresh(), 10), 'id');
    $week = app(WeeklyReport::class)->facts($this->ws->fresh(), $this->now->startOfWeek()->subWeek());
    $home = app(CurrentWorkspace::class)->run($this->ws, fn () => app(HomeOverview::class)->handle($this->ws->fresh(), $this->owner)['today']);
    $home = collect([...$home['points'], ...$home['more']])->where('group', 'insights')->map(fn (array $p) => substr($p['key'], strlen('insight:')))->values()->all();
    $overview = $this->actingAs($this->owner)->getJson("{$url}/analytics/overview")->assertOk()->json('data.insights');
    $results = collect($this->actingAs($this->owner)->getJson("{$url}/sections/results")->assertOk()->json('figures'))->firstWhere('key', 'open_insights');
    expect($top)->toBe([$other->publicId()])->and(array_column($week['insights'], 'id'))->toBe([$other->publicId()])
        ->and($home)->toBe([$other->publicId()])->and(array_column($overview, 'id'))->toBe([$other->publicId()])
        ->and($results['value'])->toBe(1)->and(insightsOpenIds($this))->toBe([$other->publicId()]);

    // Quedaron atendidas desde que se prendieron, también la que estaba pospuesta.
    foreach ([$cart, $second, $later] as $insight) {
        $insight->refresh();
        expect($insight->status)->toBe('actioned')->and($insight->recommended_action['done']['refs']['flows'])->toHaveCount(1)
            ->and(now()->parse($insight->recommended_action['done']['at'])->equalTo($activated->startOfSecond()))->toBeTrue()
            ->and($insight->snoozed_until)->toBeNull();
    }
});

it('si la estrategia solo aliviaba el problema, sigue abierta con el enlace para revisarlo', function () {
    insightEmailChannel($this);
    $see = ['label' => 'Ver el embudo', 'to' => 'analitica/embudo'];
    $action = ['label' => 'Recupera los carritos mientras lo arreglas', 'to' => 'estrategias/abandoned_cart', 'kind' => 'activate_strategy', 'payload' => ['strategy_key' => 'abandoned_cart'], 'also' => $see];
    $insight = insightWithAction($this, $action, 'conversion_drop');
    $plain = insightWithAction($this, Arr::except($action, 'also'), 'conversion_drop');
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(CreateFlowFromLibrary::class)->handle('abandoned_cart', true, $this->owner->id));
    $rows = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights")->assertOk()->json('data'))->keyBy('id');
    expect($rows)->toHaveCount(2)->and($rows[$insight->publicId()]['status'])->toBe('new')->and($rows[$insight->publicId()]['action'])->toBe($see)
        ->and($rows[$plain->publicId()]['action'])->toBe(['label' => 'Ver la estrategia', 'to' => 'estrategias/abandoned_cart']);
});

it('un clic que quedó a medias se recuerda: al terminar de prender la estrategia, la recomendación queda atendida', function () {
    $insight = insightWithAction($this, ['label' => 'Recuérdales', 'to' => 'estrategias/browse_abandonment', 'kind' => 'activate_strategy', 'payload' => ['strategy_key' => 'browse_abandonment']], 'viewed_not_bought');
    $res = insightAct($this, $insight);
    expect($res->json('result'))->toBe('strategy_needs_setup')->and($res->json('insight.action'))->not->toHaveKey('started')
        ->and($insight->refresh()->status)->toBe('new');

    // Conecta el correo que faltaba y la prende en la pantalla de la estrategia.
    insightEmailChannel($this);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/strategies/browse_abandonment/activate")->assertOk();
    expect(insightsOpenIds($this))->toBe([]);
    $insight->refresh();
    expect($insight->status)->toBe('actioned')->and($insight->recommended_action)->not->toHaveKey('started')
        ->and($insight->recommended_action['done']['refs']['flows'])->toHaveCount(1);
});

it('volver a abrir una atendida la deja abierta, con el enlace para ver lo que se prendió', function () {
    insightEmailChannel($this);
    $insight = insightCartFlow($this);
    expect(insightAct($this, $insight)->json('result'))->toBe('flow_activated');
    $url = "/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}";
    $this->actingAs($this->owner)->patchJson($url, ['status' => 'seen'])->assertOk()
        ->assertJsonPath('status', 'seen')->assertJsonPath('done', null)->assertJsonPath('action.to', 'estrategias/abandoned_cart');
    expect(insightsOpenIds($this))->toBe([$insight->publicId()]);
});

it('las de otro negocio no se cierran', function () {
    insightEmailChannel($this);
    $mine = insightCartFlow($this);
    $theirs = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $other = app(CurrentWorkspace::class)->run($theirs, fn () => Insight::query()->create(['detector_key' => 'essential_flow_inactive', 'severity' => 'opportunity', 'title' => 'Prueba', 'facts' => [],
        'recommended_action' => $mine->recommended_action, 'status' => 'new', 'fingerprint' => 'essential_flow_inactive:x', 'valid_until' => now()->addDays(7)]));
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(CreateFlowFromLibrary::class)->handle('abandoned_cart', true, $this->owner->id));
    expect(TopInsights::facts($this->ws->fresh()))->toBe([])->and(TopInsights::facts($theirs->fresh()))->toHaveCount(1)
        ->and(Insight::withoutWorkspaceScope()->whereKey($other->id)->value('status'))->toBe('new');
});

it('dice lo que vendió cada recomendación atendida, solo desde que se atendió y sin contar dos veces', function () {
    insightEmailChannel($this);
    // La gemela: otra recomendación que lleva a la misma automatización.
    $twin = insightCartFlow($this, 'cart_abandonment_products', ['created_at' => now()->subDays(3)]);
    $insight = insightCartFlow($this, 'essential_flow_inactive', ['created_at' => now()->subDays(3)]);
    $this->travel(-2)->days();
    expect(insightAct($this, $insight)->json('result'))->toBe('flow_activated');
    $this->travelBack();
    $flowId = (string) DB::table('flows')->where('workspace_id', $this->ws->id)->where('template_key', 'abandoned_cart')->value('id');
    $insight->refresh();
    expect($insight->recommended_action['done']['refs']['flows'])->toBe([$flowId]);

    // Una venta del flujo antes de atenderla no cuenta; dos después, sí; una cancelada, no.
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 90000, 'paid_at' => now()->subDays(5), 'created_at' => now()->subDays(5)]);
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 120000, 'paid_at' => now()->subDay(), 'created_at' => now()->subDay()]);
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 80000, 'paid_at' => now()->subHours(3), 'created_at' => now()->subHours(3)]);
    insightsOrder($this, ['attributed_flow_id' => $flowId, 'total_ws' => 50000, 'status' => 'cancelled', 'paid_at' => now()->subHours(2), 'created_at' => now()->subHours(2)]);
    // Un enlace no se mide en ventas.
    insightAct($this, insightWithAction($this, ['label' => 'Ver', 'to' => 'analitica/canales'], 'channel_ltv'));

    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights?status=actioned")->assertOk();
    $rows = collect($res->json('data'))->keyBy('id');
    // La gemela también quedó atendida, y el total del mes no cuenta dos veces la automatización de las dos.
    expect($rows[$insight->publicId()]['outcome'])->toMatchArray(['revenue' => '200000.00', 'orders' => 2])
        ->and($rows[$twin->publicId()]['outcome'])->toMatchArray(['revenue' => '200000.00', 'orders' => 2])
        ->and($rows->firstWhere('detector', 'channel_ltv')['outcome'])->toBeNull()
        ->and($res->json('meta.actioned_sales'))->toMatchArray(['revenue' => '200000.00', 'orders' => 2]);

    $one = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}")->assertOk();
    expect($one->json('outcome.revenue'))->toBe('200000.00');
});

it('un flujo que ya estaba activo antes de la recomendación no cuenta como lo que hizo', function () {
    insightEmailChannel($this);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(CreateFlowFromLibrary::class)->handle('abandoned_cart', true, $this->owner->id));
    $this->travel(1)->days();
    $second = insightCartFlow($this, 'cart_abandonment_products');
    expect(insightAct($this, $second)->json('result'))->toBe('already_active')
        ->and($second->refresh()->recommended_action['done']['refs'])->toBe([]);
});
