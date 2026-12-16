<?php

use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Recommendations\Support\StoreTheme;
use App\Domain\Workspaces\Models\Workspace;
use Tests\Feature\Recommendations\Support\CommerceFixtures;

uses(CommerceFixtures::class);

/*
 * Los espacios de la tienda con el color de la marca (0.30.0, W2): `theme` de primer nivel en widgets.json y el color
 * del estilo «marca» en la vista previa de los banners, con el texto que se lee encima.
 */
beforeEach(function () {
    $this->commerceSetUp();
    $this->key = $this->site->public_key;
});

function storeThemeTestColor(Workspace $ws, mixed $kit): void
{
    $ws->forceFill(['brand_kit' => $kit])->save();
    WidgetsCache::bump($ws->id);
}

it('lee el color de la marca con su texto legible y no inventa uno', function () {
    expect(StoreTheme::for($this->ws))->toBeNull();
    storeThemeTestColor($this->ws, ['color' => 'rojo']);
    expect(StoreTheme::for($this->ws->fresh()))->toBeNull();
    storeThemeTestColor($this->ws, ['color' => '#7a1f1f', 'detected' => ['color' => '#000000']]);
    expect(StoreTheme::for($this->ws->fresh()))->toBe(['accent' => '#7A1F1F', 'accent_text' => '#FFFFFF']);
    // Un amarillo con texto blanco no se lee: va casi negro.
    storeThemeTestColor($this->ws, ['color' => '#FACC15']);
    expect(StoreTheme::for($this->ws->fresh()))->toBe(['accent' => '#FACC15', 'accent_text' => '#111827']);
});

it('widgets.json trae el color de la tienda solo si el negocio lo tiene', function () {
    $res = $this->getJson("/p/{$this->key}/widgets.json?page_type=product&path=/p/88")->assertOk();
    expect($res->json())->not->toHaveKey('theme');

    storeThemeTestColor($this->ws, ['color' => '#0E7490']);
    $res = $this->getJson("/p/{$this->key}/widgets.json?page_type=product&path=/p/88")->assertOk();
    expect($res->json('theme'))->toBe(['accent' => '#0E7490', 'accent_text' => '#FFFFFF'])
        ->and($res->headers->get('Cache-Control'))->toContain('public');
});

it('la lista de banners da el color del estilo «marca» para la vista previa', function () {
    $api = '/api/w/'.$this->ws->publicId().'/onsite-commerce/banners';
    expect($this->actingAs($this->owner)->getJson($api)->assertOk()->json('store_color'))->toBeNull();
    storeThemeTestColor($this->ws, ['color' => '#FACC15']);
    expect($this->actingAs($this->owner)->getJson($api)->assertOk()->json('store_color'))->toBe(['accent' => '#FACC15', 'accent_text' => '#111827']);
});

it('la lista de banners da la dirección de cada sitio para llenar el enlace del botón (0.61.0)', function () {
    $api = '/api/w/'.$this->ws->publicId().'/onsite-commerce/banners';
    $sites = $this->actingAs($this->owner)->getJson($api)->assertOk()->json('sites');
    expect($sites)->toHaveCount(1)
        ->and($sites[0])->toBe(['id' => $this->site->publicId(), 'name' => $this->site->name, 'url' => $this->site->url]);
});
