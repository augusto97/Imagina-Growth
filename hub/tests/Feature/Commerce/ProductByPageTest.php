<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Support\ProductPage;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * El producto que mira la persona en una tienda sin nuestro plugin (0.95.0): sale de la dirección de la página, dentro de esa web y de ese negocio.
 */

function pagProduct(Site $site, string $id, string $url, array $extra = []): Product
{
    return app(CurrentWorkspace::class)->run(Workspace::query()->findOrFail($site->workspace_id), fn () => Product::query()->create($extra + [
        'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'external_id' => $id, 'type' => 'simple', 'name' => 'Producto '.$id, 'permalink' => $url,
        'page_key' => ProductPage::key($url), 'price' => '45000.00', 'currency' => 'COP', 'status' => 'publish', 'content_hash' => $id,
    ]));
}

beforeEach(function () {
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Ropa Demo');
    $this->shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    pagProduct($this->shop, '88-roja', 'https://mitienda.com/products/camiseta?variant=1', ['parent_external_id' => '88']);
    pagProduct($this->shop, '88', 'https://mitienda.com/products/camiseta');
    pagProduct($this->shop, '90', 'https://mitienda.com/products/gorra', ['deleted_at' => now()]);
});

it('es el principal, no una de sus variantes, aunque la persona llegue por una colección o un anuncio', function () {
    expect(ProductPage::find($this->shop, 'https://www.mitienda.com/collections/nuevo/products/camiseta?variant=1&utm_source=ig')?->external_id)->toBe('88');
});

it('no dice nada de una página que no es de un producto, de uno que ya no está ni de otra web', function () {
    $other = $this->scriptSite($this->ws, 'otra.com', 'shopify');
    $stranger = $this->scriptSite($this->workspaceFor($this->userWith2fa(), 'Otro negocio'), 'ajena.com', 'shopify');

    expect(ProductPage::find($this->shop, 'https://mitienda.com/pages/contacto'))->toBeNull()
        ->and(ProductPage::find($this->shop, 'https://mitienda.com/products/gorra'))->toBeNull()
        ->and(ProductPage::find($this->shop, 'https://mitienda.com/'))->toBeNull()
        ->and(ProductPage::find($other, 'https://otra.com/products/camiseta'))->toBeNull()
        ->and(ProductPage::find($stranger, 'https://ajena.com/products/camiseta'))->toBeNull();
});
