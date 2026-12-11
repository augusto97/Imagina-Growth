<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Vista previa fiel de los widgets (0.30.0, W1; hub/CLAUDE.md §4): nadie pinta el widget de otro negocio, y la página de
 * ejemplo nunca toma el catálogo, el sitio ni los textos legales de otro espacio de trabajo.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        $this->{$k} = compact('owner', 'ws', 'site');
    }
    DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->b['ws']->id, 'site_id' => $this->b['site']->id, 'external_id' => '7', 'type' => 'simple',
        'name' => 'Producto del negocio B', 'permalink' => 'https://tienda-b.co/p/7', 'price' => '50000.00', 'currency' => 'COP',
        'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => md5('7'), 'purchases_30d' => 99, 'created_at' => now(), 'updated_at' => now()]);
});

it('nadie pinta el widget de otro negocio y la página de ejemplo no toma su catálogo', function () {
    $theirs = $this->actingAs($this->b['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/onsite/widgets", ['name' => 'B', 'kind' => 'popup'])->assertCreated()->json('id');
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/onsite/widgets/{$theirs}/preview", [])->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/onsite/widgets/{$theirs}/preview", [])->assertNotFound();

    $mine = $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/onsite/widgets", ['name' => 'A', 'kind' => 'popup'])->assertCreated()->json('id');
    $html = $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/onsite/widgets/{$mine}/preview", [])->assertOk()->json('html');
    expect($html)->not->toContain('Producto del negocio B')->not->toContain('tienda-b.co')->not->toContain('Negocio b')
        ->toContain('Camisa de lino azul')->toContain('Negocio a');

    // Y el de B sí ve su producto.
    $html = $this->actingAs($this->b['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/onsite/widgets/{$theirs}/preview", [])->assertOk()->json('html');
    expect($html)->toContain('Producto del negocio B');
});
