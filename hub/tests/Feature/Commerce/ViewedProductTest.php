<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Support\ProductPage;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Qué producto se vio en una web sin nuestro plugin (0.95.0, docs/diseno/en-cualquier-web.md §2): el navegador dice el ID de la plataforma, si lo sabe, y el hub
 * lo cambia por el del archivo que tenga esa dirección. Así «lo que vio» habla de los mismos productos que busca el agente y que salen en los anuncios.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Ropa Demo');
    $this->shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
});

function viewedInFeed(Site $site, string $id, string $url, array $extra = []): Product
{
    return app(CurrentWorkspace::class)->run(Workspace::query()->findOrFail($site->workspace_id), fn () => Product::query()->create($extra + [
        'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'external_id' => $id, 'type' => 'simple', 'name' => 'Camiseta', 'permalink' => $url,
        'page_key' => ProductPage::key($url), 'price' => '45000.00', 'currency' => 'COP', 'status' => 'publish', 'stock_status' => 'instock', 'content_hash' => $id,
    ]));
}

/** Lo que manda el script al abrir una página: la visita y, si reconoció el producto, que lo vio. */
function viewedOn(object $test, Site $site, string $url, ?string $said, string $type = 'product'): array
{
    $about = fn (string $event, array $props): array => $test->envelope($site, $event, $props, [
        'schema_version' => 28, 'source' => ['type' => 'browser', 'platform' => 'web', 'sdk' => 'tracker/1.0.0'], 'identity' => ['anonymous_id' => 'a_'.str()->ulid()],
        'context' => ['page' => ['url' => $url, 'path' => (string) parse_url($url, PHP_URL_PATH), 'title' => 'Página'], 'page_type' => $type],
    ]);
    $events = [$about('page.viewed', array_filter(['page_type' => $type, 'object_id' => $said, 'object_type' => $said !== null ? 'product' : null]))];
    if ($said !== null) {
        $events[] = $about('product.viewed', ['product_id' => $said, 'variation_id' => '44001', 'name' => 'Camiseta', 'price' => '45000.00', 'currency' => 'COP']);
    }
    $test->call('POST', '/v1/b', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://'.$site->host, 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/143.0', 'REMOTE_ADDR' => '181.50.3.4'],
        json_encode(['k' => $site->public_key, 'events' => $events]))->assertStatus(202)->assertJsonPath('accepted', count($events));
    $test->runWorker();

    return $test->chRows(Workspace::query()->findOrFail($site->workspace_id),
        'SELECT event, page_type, product_id, toString(properties.object_id) AS object_id, toString(properties.variation_id) AS variation_id FROM events WHERE workspace_id = {workspace_id:UInt32} ORDER BY event');
}

it('el producto que vio es el del archivo, no el número de la plataforma', function () {
    viewedInFeed($this->shop, 'CAM-88', 'https://mitienda.com/products/camiseta');

    [$page, $product] = viewedOn($this, $this->shop, 'https://mitienda.com/es/collections/nuevo/products/camiseta?variant=44001', '7654321098765');

    expect($product)->toMatchArray(['event' => 'product.viewed', 'product_id' => 'CAM-88', 'variation_id' => ''])
        ->and($page)->toMatchArray(['event' => 'page.viewed', 'page_type' => 'product', 'object_id' => 'CAM-88']);
});

it('una web a la medida que no dice nada de su producto: lo dice la dirección', function () {
    viewedInFeed($this->shop, '88', 'https://mitienda.com/producto.php?id=88');

    expect(viewedOn($this, $this->shop, 'https://mitienda.com/producto.php?id=88', null, 'other'))->toHaveCount(1)
        ->sequence(fn ($row) => $row->toMatchArray(['page_type' => 'product', 'object_id' => '88']));
});

it('si la dirección no está en el archivo se queda lo que dijo la página', function () {
    viewedInFeed($this->shop, 'CAM-88', 'https://mitienda.com/products/camiseta');

    [$page, $product] = viewedOn($this, $this->shop, 'https://mitienda.com/products/no-esta', '555');

    expect($product)->toMatchArray(['product_id' => '555', 'variation_id' => '44001'])->and($page['object_id'])->toBe('555');
});

it('una dirección de otra web o de otro negocio no trae su producto', function () {
    $mine = $this->scriptSite($this->ws, 'otra-mia.com', 'wix');
    $stranger = $this->scriptSite($this->workspaceFor($this->userWith2fa(), 'Otro negocio'), 'ajena.com', 'shopify');
    viewedInFeed($mine, 'OTRA-1', 'https://otra-mia.com/products/camiseta');
    viewedInFeed($stranger, 'AJENO-1', 'https://ajena.com/products/camiseta');

    [, $product] = viewedOn($this, $this->shop, 'https://mitienda.com/products/camiseta', '555');

    expect($product['product_id'])->toBe('555');
});

it('en una tienda con el plugin no se toca nada: su número ya es el del catálogo', function () {
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    viewedInFeed($store, 'RARO-1', 'https://tienda.co/producto/camiseta');

    [, $product] = viewedOn($this, $store, 'https://tienda.co/producto/camiseta', '88');

    expect($product)->toMatchArray(['product_id' => '88', 'variation_id' => '44001']);
});
