<?php

use App\Analytics\Ch;
use App\Domain\Measurement\Jobs\AttributeOrder;
use App\Domain\Recommendations\Models\OnsiteBanner;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Recomendaciones y banners medidos (0.30.0, W5; hub/CLAUDE.md §4): las vistas, los clics, lo agregado y las ventas de
 * un espacio de trabajo nunca aparecen en otro, ni cuando un evento del navegador trae el banner de otro espacio.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['timezone' => 'America/Bogota'])->save();
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        $banner = app(CurrentWorkspace::class)->run($ws, fn () => OnsiteBanner::query()->create(['workspace_id' => $ws->id, 'name' => "Banner {$k}",
            'placement' => 'top', 'audience' => 'pending_cart', 'text' => 'Hola', 'style' => 'brand']));
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'banner');
    }
    $event = function (object $w, string $event, array $props, string $anon, string $product = ''): void {
        app(Ch::class)->insert('events', [[
            'workspace_id' => $w->ws->ch_id, 'site_id' => $w->site->ch_id, 'event_id' => (string) Str::uuid7(), 'event' => $event,
            'occurred_at' => now()->subHours(3)->utc()->format('Y-m-d H:i:s.v'), 'received_at' => now()->utc()->format('Y-m-d H:i:s.v'),
            'source_type' => 'browser', 'anonymous_id' => $anon, 'session_id' => 's-'.$anon, 'contact_id' => '', 'product_id' => $product,
            'revenue' => '0', 'properties' => $props,
        ]]);
    };
    // A: vistas, clics y un agregado de A; el mismo visitante (`anon-1`) también anda por la tienda de B.
    $event($this->a, 'recommendation.viewed', ['kind' => 'trending', 'product_ids' => ['A']], 'anon-1');
    $event($this->a, 'recommendation.clicked', ['kind' => 'trending', 'product_id' => 'A', 'position' => 1], 'anon-1', 'A');
    $event($this->a, 'banner.viewed', ['banner_id' => 'bn_'.$this->a->banner->id, 'placement' => 'top'], 'anon-1');
    $event($this->a, 'banner.clicked', ['banner_id' => 'bn_'.$this->a->banner->id, 'placement' => 'top'], 'anon-1');
    // B: un navegador manda en B el banner de A, y un agregado al carrito del mismo visitante (no es un clic de B).
    $event($this->b, 'banner.clicked', ['banner_id' => 'bn_'.$this->a->banner->id, 'placement' => 'top'], 'anon-1');
    $event($this->b, 'cart.item_added', ['product_id' => 'A', 'qty' => 1], 'anon-1', 'A');
    // Un pedido de A atribuido a su banner.
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->a->ws->id, 'site_id' => $this->a->site->id,
        'external_id' => '100', 'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => 70000, 'total_ws' => 70000,
        'attributed_banner_id' => $this->a->banner->id, 'created_at' => now()->subHour(), 'updated_at' => now(), 'paid_at' => now()->subHour()]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada espacio de trabajo ve solo sus vistas, clics y ventas de recomendaciones y banners', function () {
    $api = fn (object $w) => '/api/w/'.$w->ws->publicId().'/onsite-commerce';

    $a = $this->actingAs($this->a->owner)->getJson($api($this->a).'/banners/stats')->assertOk();
    expect($a->json('banners'))->toHaveCount(1)
        ->and($a->json('banners.0'))->toMatchArray(['id' => 'bn_'.$this->a->banner->id, 'views' => 1, 'clicks' => 1, 'orders' => 1, 'revenue' => '70000.00']);
    expect($this->actingAs($this->a->owner)->getJson($api($this->a).'/recommendations/stats')->assertOk()->json('totals'))
        ->toMatchArray(['views' => 1, 'clicks' => 1, 'added' => 0]);

    // B no ve el banner de A aunque su navegador lo haya mandado, ni sus ventas, ni las recomendaciones de A.
    $b = $this->actingAs($this->b->owner)->getJson($api($this->b).'/banners/stats')->assertOk();
    expect($b->json('banners.*.id'))->toBe(['bn_'.$this->b->banner->id])
        ->and($b->json('totals'))->toMatchArray(['views' => 0, 'clicks' => 0, 'added' => 0, 'orders' => 0, 'revenue' => '0.00']);
    expect($this->actingAs($this->b->owner)->getJson($api($this->b).'/recommendations/stats')->assertOk()->json('totals'))
        ->toMatchArray(['views' => 0, 'clicks' => 0, 'added' => 0, 'orders' => 0]);

    // El dueño de B no abre los resultados de A.
    $this->actingAs($this->b->owner)->getJson($api($this->a).'/banners/stats')->assertNotFound();
});

it('un pedido de B no se atribuye al banner de A aunque el evento llegue a B con su ID', function () {
    $order = strtoupper((string) Str::ulid());
    DB::table('orders')->insert(['id' => $order, 'workspace_id' => $this->b->ws->id, 'site_id' => $this->b->site->id, 'external_id' => '200',
        'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => 10000, 'total_ws' => 10000,
        'created_at' => now(), 'updated_at' => now(), 'paid_at' => now()]);
    AttributeOrder::dispatchSync($this->b->ws->id, $this->b->site->id, '200', ['anonymous_id' => 'anon-1']);

    expect(DB::table('orders')->where('id', $order)->value('attributed_banner_id'))->toBeNull();
});
