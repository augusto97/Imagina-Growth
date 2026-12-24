<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FeedFiles;

/*
 * «Tus productos» en la página de la web (0.95.0, docs/diseno/en-cualquier-web.md §4): pegar el enlace o subir el archivo, mirar la muestra, usarlos,
 * contestar lo que falte, actualizarlos ahora y quitarlos.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->user = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->user, 'Mi tienda', 'USD');
    $this->site = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $this->api = "/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}/product-feed";
    $this->sent = FeedFiles::rss([FeedFiles::item('1', 'Tenis', '15.000'), FeedFiles::item('2', 'Gorra', '20.000')]);
    Http::fake(fn () => Http::response($this->sent));
    $this->actingAs($this->user);
});

it('se conecta de punta a punta: enlace, pregunta, muestra, usar, actualizar y quitar', function () {
    $this->getJson($this->api)->assertOk()->assertJsonPath('feed', null)->assertJsonPath('draft', null)->assertJsonPath('removed', null)
        ->assertJsonPath('suggested_url', 'https://mitienda.com/collections/all.atom')->assertJsonPath('platform', 'shopify')->assertJsonPath('shop', true);

    // Sin «https://» también sirve, y la clave no vuelve nunca.
    $got = $this->postJson($this->api, ['url' => ' mitienda.com/f/products.xml?token=SECRETO '])->assertOk()
        ->assertJsonPath('draft.link', 'mitienda.com/f/products.xml?…')->assertJsonPath('draft.task', null)
        ->assertJsonPath('draft.look.products', 2)->assertJsonPath('draft.look.question.kind', 'currency')->assertJsonPath('draft.look.question.raw', '15.000');
    expect($got->content())->not->toContain('SECRETO');

    // Primero la moneda y, como en dólares «15.000» puede ser quince o quince mil, después cómo se lee.
    $this->postJson("{$this->api}/use")->assertStatus(409);
    $this->putJson("{$this->api}/answers", ['currency' => 'USD'])->assertOk()->assertJsonPath('draft.look.question', ['kind' => 'decimal', 'name' => 'Tenis', 'raw' => '15.000', 'options' => [
        ['value' => ',', 'price' => '15000.00', 'currency' => 'USD'], ['value' => '.', 'price' => '15.00', 'currency' => 'USD'],
    ]]);
    $this->putJson("{$this->api}/answers", ['decimal' => '.'])->assertOk()->assertJsonPath('draft.look.question', null)->assertJsonPath('draft.look.sample.0.price', '15.00');
    expect(Product::withoutWorkspaceScope()->count())->toBe(0);

    $this->postJson("{$this->api}/use")->assertOk()->assertJsonPath('draft', null)->assertJsonPath('feed.products', 2)->assertJsonPath('feed.history.0.kind', 'started')->assertJsonPath('feed.stale', false);
    expect(Product::withoutWorkspaceScope()->where('site_id', $this->site->id)->pluck('price', 'name')->all())->toEqual(['Tenis' => '15.00', 'Gorra' => '20.00']);

    $this->sent = FeedFiles::rss([FeedFiles::item('1', 'Tenis', '16.000'), FeedFiles::item('2', 'Gorra', '20.000', ['availability' => 'out_of_stock'])]);
    $this->postJson("{$this->api}/refresh")->assertOk()->assertJsonPath('feed.history.0.kind', 'updated')->assertJsonPath('feed.history.0.prices', 1)->assertJsonPath('feed.history.0.sold_out', 1);

    $this->deleteJson($this->api)->assertOk()->assertJsonPath('feed', null)->assertJsonPath('removed.products', 2);
    expect(Product::withoutWorkspaceScope()->whereNull('deleted_at')->count())->toBe(0);
    $this->postJson("{$this->api}/undo")->assertOk()->assertJsonPath('feed.products', 2)->assertJsonPath('removed', null);
    expect(Product::withoutWorkspaceScope()->whereNull('deleted_at')->count())->toBe(2);

    $said = DB::table('audit_logs')->where('action', 'like', 'product_feed.%')->orderBy('id')->get(['action', 'changes']);
    expect($said->pluck('action')->all())->toBe(['product_feed.answered', 'product_feed.answered', 'product_feed.used', 'product_feed.removed', 'product_feed.restored'])
        ->and($said->pluck('changes')->implode(''))->not->toContain('SECRETO');
});

it('un enlace que no sirve dice qué pasó y qué hacer', function () {
    $this->postJson($this->api, ['url' => 'hola'])->assertStatus(422)->assertJsonPath('errors.url.0', 'Ese enlace no es válido. Cópialo completo: empieza por https://.');
    $this->postJson($this->api, [])->assertStatus(422);

    $this->sent = '<!DOCTYPE html><html><body>Mi tienda</body></html>';
    $this->postJson($this->api, ['url' => 'https://mitienda.com/productos'])->assertOk()->assertJsonPath('draft.look', null)
        ->assertJsonPath('draft.problem.reason', 'page')->assertJsonPath('draft.problem.title', 'Ese enlace abre una página, no el archivo');
    $this->postJson("{$this->api}/use")->assertStatus(409);
    $this->deleteJson("{$this->api}/draft")->assertOk()->assertJsonPath('draft', null);
    expect(ProductFeed::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('también se sube un archivo, y ese no se actualiza solo', function () {
    $csv = "id\ttitle\tprice\tlink\tavailability\n1\tTenis\t15.50 USD\thttps://mitienda.com/p/1\tin_stock\n";
    $this->post($this->api, ['file' => UploadedFile::fake()->createWithContent('mis productos.txt', $csv)], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('draft.source', 'file')->assertJsonPath('draft.filename', 'mis productos.txt')->assertJsonPath('draft.link', null)->assertJsonPath('draft.look.products', 1);
    $this->postJson("{$this->api}/use")->assertOk()->assertJsonPath('feed.source', 'file')->assertJsonPath('feed.next_at', null);
    $this->postJson("{$this->api}/refresh")->assertStatus(409);
    expect(Storage::disk('local')->allFiles())->toHaveCount(1); // el que subió ya no está: queda lo leído

    $this->post($this->api, ['file' => UploadedFile::fake()->create('grande.xml', 20481)], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'El archivo pesa más de 20 MB. Comprímelo en .zip y súbelo otra vez.');
});

it('un cambio grande espera a que alguien diga que sí', function () {
    $this->sent = FeedFiles::rss(array_map(fn (int $i) => FeedFiles::item("P{$i}", "Producto {$i}", '10.50 USD'), range(1, 10)));
    $this->postJson($this->api, ['url' => 'https://mitienda.com/f.xml'])->assertOk();
    $this->postJson("{$this->api}/use")->assertOk();
    $this->sent = FeedFiles::rss(array_map(fn (int $i) => FeedFiles::item("P{$i}", "Producto {$i}", '10.50 USD'), range(1, 3)));
    $this->postJson("{$this->api}/refresh")->assertOk()->assertJsonPath('feed.question', ['kind' => 'fewer', 'before' => 10, 'after' => 3, 'examples' => [], 'answered' => false]);
    $this->postJson("{$this->api}/decide", ['answer' => 'quizas'])->assertStatus(422);
    $this->postJson("{$this->api}/decide", ['answer' => 'no'])->assertOk()->assertJsonPath('feed.question.answered', true)->assertJsonPath('feed.products', 10);
    $this->postJson("{$this->api}/decide", ['answer' => 'yes'])->assertOk()->assertJsonPath('feed.question', null)->assertJsonPath('feed.products', 3);
    $this->postJson("{$this->api}/decide", ['answer' => 'yes'])->assertStatus(409);
});

it('«Actualizar ahora» tiene tope, y mientras se actualiza no se pide otra vez', function () {
    $this->sent = FeedFiles::rss([FeedFiles::item('1', 'Tenis', '15.50 USD')]);
    $this->postJson($this->api, ['url' => 'https://mitienda.com/f.xml'])->assertOk();
    $this->postJson("{$this->api}/use")->assertOk();
    Queue::fake();
    $this->postJson("{$this->api}/refresh")->assertOk()->assertJsonPath('feed.task', 'refreshing');
    $this->postJson("{$this->api}/refresh")->assertStatus(409)->assertJsonPath('message', 'Ya se están actualizando. Espera un momento.');
    foreach (range(1, 6) as $i) {
        ProductFeed::query()->withoutGlobalScopes()->update(['task' => null]);
        $last = $this->postJson("{$this->api}/refresh");
    }
    $last->assertStatus(429)->assertHeader('Retry-After');
});

it('es de quien administra las conexiones, y de una web que puede tenerlos', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->getJson($this->api)->assertForbidden();
    foreach ([['postJson', ''], ['putJson', '/answers'], ['postJson', '/use'], ['postJson', '/refresh'], ['postJson', '/decide'], ['postJson', '/undo'], ['deleteJson', '/draft'], ['deleteJson', '']] as [$verb, $path]) {
        $this->{$verb}($this->api.$path, ['url' => 'https://mitienda.com/f.xml'])->assertForbidden();
    }

    // Con WooCommerce y el plugin, los productos ya llegan de la tienda.
    [$store] = $this->connectedSite($this->ws, 'tienda.com');
    $this->actingAs($this->user)->getJson("/api/w/{$this->ws->publicId()}/sites/{$store->publicId()}/product-feed")->assertNotFound();
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->site->forceFill(['removed_at' => now()])->save());
    $this->getJson($this->api)->assertNotFound();
});
