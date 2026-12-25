<?php

use App\Domain\Commerce\Feed\Actions\ConnectProductFeed;
use App\Domain\Commerce\Feed\Actions\RemoveProductFeed;
use App\Domain\Commerce\Feed\Actions\UseProductFeed;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Models\ProductFeed;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FeedFiles;

/*
 * Los productos desde el archivo (0.95.0): dos negocios con la misma dirección y los mismos códigos de producto. Nadie ve, cambia ni quita los del otro.
 */

beforeEach(function () {
    Storage::fake('local');
    Http::fake(fn ($r) => Http::response(FeedFiles::rss([FeedFiles::item('1', str_contains($r->url(), 'de-a') ? 'Tenis de A' : 'Tenis de B', '100000 COP', ['product_type' => 'Calzado'])])));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}", 'COP');
        $site = $this->scriptSite($ws, 'mitienda.com', 'shopify');
        app(CurrentWorkspace::class)->run($ws, function () use ($site, $owner, $k) {
            app(UseProductFeed::class)->handle(app(ConnectProductFeed::class)->link($site, "https://mitienda.com/de-{$k}.xml", $owner)->refresh());
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'site' => $site, 'api' => "/api/w/{$ws->publicId()}/sites/{$site->publicId()}/product-feed"];
    }
    $this->names = fn (object $k) => app(CurrentWorkspace::class)->run($k->ws, fn () => Product::query()->whereNull('deleted_at')->pluck('name')->all());
});

afterEach(fn () => FeedFiles::clean());

it('cada negocio tiene los suyos, aunque la dirección y los códigos sean los mismos', function () {
    expect(($this->names)($this->a))->toBe(['Tenis de A'])->and(($this->names)($this->b))->toBe(['Tenis de B']);

    app(CurrentWorkspace::class)->run($this->a->ws, fn () => app(RemoveProductFeed::class)->handle(ProductFeed::activeFor($this->a->site)));
    expect(($this->names)($this->a))->toBe([])->and(($this->names)($this->b))->toBe(['Tenis de B'])
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => ProductCategory::query()->whereNull('deleted_at')->count()))->toBe(1);
});

it('nadie llega al archivo de otro negocio, ni por su dirección ni por la suya', function () {
    $this->actingAs($this->b->owner);
    $mixed = "/api/w/{$this->b->ws->publicId()}/sites/{$this->a->site->publicId()}/product-feed";
    foreach ([$this->a->api, $mixed] as $api) {
        $this->getJson($api)->assertNotFound();
        $this->postJson($api, ['url' => 'https://mitienda.com/otro.xml'])->assertNotFound();
        $this->putJson("{$api}/answers", ['currency' => 'USD'])->assertNotFound();
        foreach (['use', 'refresh', 'undo'] as $path) {
            $this->postJson("{$api}/{$path}")->assertNotFound();
        }
        $this->postJson("{$api}/decide", ['answer' => 'yes'])->assertNotFound();
        $this->deleteJson("{$api}/draft")->assertNotFound();
        $this->deleteJson($api)->assertNotFound();
    }
    expect(($this->names)($this->a))->toBe(['Tenis de A'])
        ->and($this->getJson($this->b->api)->assertOk()->json('feed.link'))->toBe('mitienda.com/de-b.xml');
});
