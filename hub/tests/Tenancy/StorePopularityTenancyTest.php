<?php

use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Popularidad del producto (0.55.0, `GET /p/{clave}/popularity`; hub/CLAUDE.md §4): la clave pública de un sitio solo
 * lee el catálogo de su sitio. El mismo ID de producto en otra tienda nunca presta sus ventas ni sus visitas.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        $this->{$k} = (object) compact('owner', 'ws', 'site');
    }
    $product = fn (object $w, int $sold, int $views) => app(CurrentWorkspace::class)->run($w->ws, fn () => DB::table('products')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->ws->id, 'site_id' => $w->site->id, 'external_id' => '88', 'type' => 'simple',
        'name' => 'Camisa', 'price' => '10000.00', 'currency' => 'COP', 'status' => 'publish', 'content_hash' => md5('88'),
        'purchases_7d' => $sold, 'purchases_30d' => $sold, 'views_30d' => $views, 'created_at' => now(), 'updated_at' => now(),
    ]));
    // El producto 88 existe en las dos tiendas: en A se vende mucho, en B nada.
    $product($this->a, 40, 900);
    $product($this->b, 0, 1);
});

it('cada sitio ve solo la popularidad de su propio catálogo', function () {
    expect($this->getJson("/p/{$this->a->site->public_key}/popularity?product_id=88")->assertOk()->json())
        ->toBe(['sold_7d' => 40, 'sold_30d' => 40, 'views_30d' => 900]);
    expect($this->getJson("/p/{$this->b->site->public_key}/popularity?product_id=88")->assertOk()->json())
        ->toBe(['sold_7d' => null, 'sold_30d' => null, 'views_30d' => null]);
});

it('un segundo sitio del mismo negocio no toma las cifras del primero', function () {
    [$other] = $this->connectedSite($this->a->ws, 'otra-tienda-a.co');
    expect($this->getJson("/p/{$other->public_key}/popularity?product_id=88")->assertOk()->json())
        ->toBe(['sold_7d' => null, 'sold_30d' => null, 'views_30d' => null]);
});
