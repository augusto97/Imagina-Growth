<?php

use App\Analytics\Ch;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Measurement\Jobs\AttributeOrder;
use App\Domain\Recommendations\Models\OnsiteBanner;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Recommendations\Support\CommerceFixtures;

uses(CommerceFixtures::class);

/*
 * Recomendaciones y banners medidos (0.30.0, revisión de módulos W5; hub/CLAUDE.md §9 paso 5 y modulos.md M16): lo que se
 * vio y se tocó en la tienda (eventos v9), lo que se agregó al carrito después y lo que se vendió, sin contar dos veces lo
 * que ya explica un mensaje o un widget.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->useIngestInfrastructure();
    $this->commerceSetUp();
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->api = '/api/w/'.$this->ws->publicId().'/onsite-commerce';
    foreach (['A', 'B', 'C'] as $id) {
        $this->commerceProduct($id, "Producto {$id}");
    }
    $this->ana = $this->commerceContact(['first_name' => 'Ana']);
    DB::table('contact_identities')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id,
        'type' => 'anonymous_id', 'value' => 'anon-ana', 'site_id' => $this->site->id, 'first_seen_at' => now()]);
    $this->banner = $this->commerceRun(fn () => OnsiteBanner::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Envío gratis',
        'placement' => 'top', 'audience' => 'pending_cart', 'text' => 'Envío gratis hoy', 'text_public' => 'Envío gratis hoy', 'style' => 'brand']));
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** Un evento del navegador directo a ClickHouse, como lo deja la ingesta. */
function onsiteStatsStoreEvent($test, string $event, array $props, DateTimeInterface $at, string $anon = 'anon-ana', string $contact = '', string $product = ''): void
{
    app(Ch::class)->insert('events', [[
        'workspace_id' => $test->ws->ch_id, 'site_id' => $test->site->ch_id, 'event_id' => (string) Str::uuid7(), 'event' => $event,
        'occurred_at' => CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.v'), 'received_at' => now()->utc()->format('Y-m-d H:i:s.v'),
        'source_type' => str_starts_with($event, 'cart.') ? 'server' : 'browser', 'anonymous_id' => $anon, 'session_id' => 's-'.$anon, 'contact_id' => $contact,
        'product_id' => $product, 'revenue' => '0', 'properties' => $props,
    ]]);
}

function onsiteStatsAttributeOrder($test, string $orderId, ?string $anon = null): object
{
    $order = DB::table('orders')->where('id', $orderId)->first();
    AttributeOrder::dispatchSync($test->ws->id, $test->site->id, (string) $order->external_id, ['anonymous_id' => $anon]);

    return DB::table('orders')->where('id', $orderId)->first();
}

it('atribuye la venta a la recomendación del producto que compró, y si no, al banner que tocó', function () {
    $bid = 'bn_'.$this->banner->id;
    onsiteStatsStoreEvent($this, 'recommendation.clicked', ['kind' => 'trending', 'product_id' => 'A', 'position' => 1], now()->subDays(2), product: 'A');
    onsiteStatsStoreEvent($this, 'recommendation.clicked', ['kind' => 'bought_together', 'product_id' => 'A', 'position' => 2], now()->subDay(), product: 'A');
    onsiteStatsStoreEvent($this, 'banner.clicked', ['banner_id' => $bid, 'placement' => 'top'], now()->subDays(3));

    // Compró A: gana la última recomendación de A; el banner también queda, pero el pedido cuenta en recomendaciones.
    $withA = onsiteStatsAttributeOrder($this, $this->commerceOrder($this->ana->id, ['A' => 1, 'C' => 1], 0));
    expect($withA->attributed_reco_kind)->toBe('bought_together')->and($withA->attributed_banner_id)->toBe($this->banner->id);

    // Compró solo B: la recomendación era de otro producto; el banner sí lleva a cualquier compra.
    $onlyB = onsiteStatsAttributeOrder($this, $this->commerceOrder($this->ana->id, ['B' => 2], 0));
    expect($onlyB->attributed_reco_kind)->toBeNull()->and($onlyB->attributed_banner_id)->toBe($this->banner->id);

    // Un pedido con mensaje atribuido no se cuenta dos veces: sigue en «Otros mensajes».
    $withMessage = $this->commerceOrder($this->ana->id, ['A' => 1], 0);
    onsiteStatsAttributeOrder($this, $withMessage);
    DB::table('orders')->where('id', $withMessage)->update(['attributed_message_id' => strtoupper((string) Str::ulid())]);

    $money = app(MoneyGenerated::class)->forWorkspace($this->ws, now()->subDays(2)->toImmutable(), now()->addDay()->toImmutable());
    $by = collect($money['modules'])->keyBy('key');
    expect($by['recommendations'])->toBe(['key' => 'recommendations', 'revenue' => '20000.00', 'orders' => 1])
        ->and($by['banners'])->toBe(['key' => 'banners', 'revenue' => '20000.00', 'orders' => 1])
        ->and($by['messages']['orders'])->toBe(1)
        ->and($money['total'])->toBe('50000.00');
    $source = app(MoneyGenerated::class)->bySource($this->ws, now()->subDays(2)->toImmutable(), now()->addDay()->toImmutable());
    expect($source['recommendations'])->toBe(['bought_together' => ['revenue' => '20000.00', 'orders' => 1]])
        ->and($source['banners'])->toBe([$this->banner->id => ['revenue' => '20000.00', 'orders' => 1]]);
    expect(collect(app(MoneyGenerated::class)->byChannel($this->ws, now()->subDays(2)->toImmutable(), now()->addDay()->toImmutable()))->firstWhere('channel', 'web'))
        ->toMatchArray(['revenue' => '40000.00', 'orders' => 2]);
});

it('sin clic en la ventana, de un visitante anónimo por la pista del pedido o de un banner de otro espacio, no atribuye', function () {
    // Fuera de la ventana (5 días).
    onsiteStatsStoreEvent($this, 'recommendation.clicked', ['kind' => 'trending', 'product_id' => 'A', 'position' => 1], now()->subDays(6), product: 'A');
    $old = onsiteStatsAttributeOrder($this, $this->commerceOrder($this->ana->id, ['A' => 1], 0));
    expect($old->attributed_reco_kind)->toBeNull();

    // Un invitado sin contacto: la pista `anonymous_id` del pedido basta.
    onsiteStatsStoreEvent($this, 'recommendation.clicked', ['kind' => 'para_ti', 'product_id' => 'B', 'position' => 3], now()->subHour(), anon: 'anon-invitado', product: 'B');
    $guest = onsiteStatsAttributeOrder($this, $this->commerceOrder(null, ['B' => 1], 0), 'anon-invitado');
    expect($guest->attributed_reco_kind)->toBe('para_ti');

    // Un banner que no es de este espacio de trabajo (el evento llega del navegador) no se guarda.
    onsiteStatsStoreEvent($this, 'banner.clicked', ['banner_id' => 'bn_01JG2M7QABCDEFGHJKMNPQRSTV', 'placement' => 'top'], now()->subHour());
    $forged = onsiteStatsAttributeOrder($this, $this->commerceOrder($this->ana->id, ['C' => 1], 0));
    expect($forged->attributed_banner_id)->toBeNull();
});

it('muestra vistas, clics, agregados al carrito y ventas por tipo y por día', function () {
    foreach (range(1, 4) as $i) {
        onsiteStatsStoreEvent($this, 'recommendation.viewed', ['kind' => 'trending', 'product_ids' => ['A', 'B']], now()->subDays(1), anon: "v{$i}");
    }
    onsiteStatsStoreEvent($this, 'recommendation.viewed', ['kind' => 'bought_together', 'product_ids' => ['A']], now()->subDays(1), anon: 'v9');
    onsiteStatsStoreEvent($this, 'recommendation.clicked', ['kind' => 'trending', 'product_id' => 'A', 'position' => 1], now()->subDays(1), anon: 'v1', product: 'A');
    onsiteStatsStoreEvent($this, 'recommendation.clicked', ['kind' => 'trending', 'product_id' => 'B', 'position' => 2], now()->subDays(1), anon: 'v2', product: 'B');
    // v1 agregó A (el mismo producto, después del clic): cuenta; v2 agregó C: no.
    onsiteStatsStoreEvent($this, 'cart.item_added', ['product_id' => 'A', 'qty' => 1], now()->subDays(1)->addMinutes(2), anon: 'v1', product: 'A');
    onsiteStatsStoreEvent($this, 'cart.item_added', ['product_id' => 'C', 'qty' => 1], now()->subDays(1)->addMinutes(2), anon: 'v2', product: 'C');
    // Fuera del periodo de 7 días.
    onsiteStatsStoreEvent($this, 'recommendation.viewed', ['kind' => 'trending', 'product_ids' => ['A']], now()->subDays(20), anon: 'v20');
    $order = $this->commerceOrder($this->ana->id, ['A' => 3], 1);
    DB::table('orders')->where('id', $order)->update(['attributed_reco_kind' => 'trending']);

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/recommendations/stats?days=7")->assertOk();
    expect($res->json('totals'))->toBe(['views' => 5, 'clicks' => 2, 'added' => 1, 'orders' => 1, 'revenue' => '30000.00', 'ctr' => 40])
        ->and($res->json('kinds.*.kind'))->toBe(['para_ti', 'bought_together', 'recently_viewed', 'best_sellers_category', 'trending', 'complete_cart'])
        ->and($res->json('kinds.4'))->toBe(['kind' => 'trending', 'views' => 4, 'clicks' => 2, 'added' => 1, 'orders' => 1, 'revenue' => '30000.00', 'ctr' => 50])
        ->and($res->json('kinds.1.ctr'))->toEqual(0)
        ->and($res->json('kinds.0.ctr'))->toBeNull()
        ->and($res->json('window_days'))->toBe(5)
        ->and($res->json('daily'))->toHaveCount(7)
        ->and($res->json('daily.5'))->toBe(['date' => '2026-12-14', 'views' => 5, 'clicks' => 2, 'orders' => 1, 'revenue' => '30000.00'])
        // El sitio de prueba no informó su plugin: cuenta como anterior al 0.1.10.
        ->and($res->json('plugin.version'))->toBe('0.1.10')
        ->and($res->json('plugin.old_sites.0.id'))->toBe($this->site->publicId());

    DB::table('sites')->where('id', $this->site->id)->update(['plugin_version' => '0.1.10']);
    $this->travel(2)->minutes();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/recommendations/stats?days=30")->assertOk()->json('plugin.old_sites'))->toBe([]);
    $this->actingAs($this->owner)->getJson("{$this->api}/recommendations/stats?days=12")->assertStatus(422);
});

it('muestra cada banner con sus vistas, clics, agregados y ventas; quien solo ve tableros también', function () {
    $bid = 'bn_'.$this->banner->id;
    $other = $this->commerceRun(fn () => OnsiteBanner::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Puntos', 'placement' => 'account',
        'audience' => 'points', 'min_points' => 100, 'text' => 'Tienes {{puntos}}', 'style' => 'vip']));
    onsiteStatsStoreEvent($this, 'banner.viewed', ['banner_id' => $bid, 'placement' => 'top'], now()->subHours(5), anon: 'v1');
    onsiteStatsStoreEvent($this, 'banner.viewed', ['banner_id' => $bid, 'placement' => 'top'], now()->subHours(5), anon: 'v2');
    onsiteStatsStoreEvent($this, 'banner.clicked', ['banner_id' => $bid, 'placement' => 'top'], now()->subHours(4), anon: 'v1');
    onsiteStatsStoreEvent($this, 'cart.item_added', ['product_id' => 'C', 'qty' => 1], now()->subHours(3), anon: 'v1', product: 'C');
    onsiteStatsStoreEvent($this, 'cart.item_added', ['product_id' => 'B', 'qty' => 1], now()->subHours(3), anon: 'v1', product: 'B');
    $order = $this->commerceOrder($this->ana->id, ['C' => 1], 0);
    DB::table('orders')->where('id', $order)->update(['attributed_banner_id' => $this->banner->id]);

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $res = $this->actingAs($viewer)->getJson("{$this->api}/banners/stats")->assertOk();
    expect($res->json('days'))->toBe(30)
        ->and($res->json('banners'))->toHaveCount(2)
        ->and(collect($res->json('banners'))->firstWhere('id', $bid))
        ->toBe(['id' => $bid, 'name' => 'Envío gratis', 'placement' => 'top', 'status' => 'active', 'views' => 2, 'clicks' => 1, 'added' => 1, 'orders' => 1, 'revenue' => '10000.00', 'ctr' => 50])
        ->and(collect($res->json('banners'))->firstWhere('id', 'bn_'.$other->id))->toMatchArray(['views' => 0, 'clicks' => 0, 'orders' => 0, 'ctr' => null])
        ->and($res->json('totals'))->toMatchArray(['views' => 2, 'clicks' => 1, 'added' => 1, 'orders' => 1, 'revenue' => '10000.00']);
});
