<?php

use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Projectors\CatalogProjector;
use App\Domain\Commerce\Support\ProductTax;
use App\Domain\Recommendations\Engine\ProductCards;
use App\Domain\Templates\Liquid\TemplateFilters;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Money\PlusTax;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Recommendations\Support\CommerceFixtures;

uses(CommerceFixtures::class);

/*
 * «Precios con IVA» (0.98.0, docs/modulos.md M18): el negocio marca qué lleva IVA y su precio se lee con «+ IVA» al final. Nunca cambia el
 * precio guardado ni lo que se cobra.
 */
beforeEach(function () {
    $this->commerceSetUp();
    $this->api = '/api/w/'.$this->ws->publicId().'/plus-tax';
    foreach ([['10', 'Ropa', null], ['11', 'Camisas', '10'], ['20', 'Libros', null]] as [$id, $name, $parent]) {
        $this->commerceRun(fn () => ProductCategory::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => $id, 'parent_external_id' => $parent, 'name' => $name, 'content_hash' => 'x']));
    }
    $this->commerceProduct('A', 'Camisa', ['11']);
    $this->commerceProduct('A-S', 'Camisa - S', [], ['parent_external_id' => 'A', 'type' => 'variation']);
    $this->commerceProduct('B', 'Novela', ['20']);
    $this->commerceProduct('C', 'Bufanda', []);
    $this->marked = fn (): array => DB::table('products')->where('workspace_id', $this->ws->id)->where('plus_tax', true)->orderBy('external_id')->pluck('external_id')->all();
    $this->pid = fn (string $id): string => $this->commerceRun(fn () => Product::query()->where('external_id', $id)->firstOrFail()->publicId());
    $this->cat = fn (string $id): string => $this->commerceRun(fn () => ProductCategory::query()->where('external_id', $id)->firstOrFail()->publicId());
    $this->put = fn (array $body) => $this->actingAs($this->owner)->putJson($this->api, $body);
});

/** @param array<string, mixed> $product */
function plusTaxSync($test, array $product): void
{
    $test->commerceRun(fn () => app(CatalogProjector::class)->project($test->ws->fresh(), $test->site, ['event' => 'catalog.product_upserted', 'occurred_at' => now()->toIso8601String(), 'properties' => $product]));
}

it('nada lleva IVA hasta que el negocio lo marca, y se marca todo, nada o unas categorías y productos', function () {
    $this->actingAs($this->owner)->getJson($this->api)->assertOk()->assertJsonPath('products.mode', 'none')->assertJsonPath('products.total', 3)->assertJsonPath('products.marked', 0);
    expect(($this->marked)())->toBe([]);

    ($this->put)(['products' => ['mode' => 'all']])->assertOk()->assertJsonPath('products.marked', 3);
    expect(($this->marked)())->toBe(['A', 'A-S', 'B', 'C']);

    // Una categoría vale también para sus subcategorías y para las tallas y los colores de sus productos.
    ($this->put)(['products' => ['mode' => 'some', 'categories' => [($this->cat)('10')], 'items' => [($this->pid)('C')]]])->assertOk()
        ->assertJsonPath('products.marked', 2)->assertJsonPath('products.categories.0.name', 'Ropa')->assertJsonPath('products.items.0.name', 'Bufanda');
    expect(($this->marked)())->toBe(['A', 'A-S', 'C'])
        ->and(DB::table('products')->where('workspace_id', $this->ws->id)->distinct()->pluck('price')->all())->toBe(['10000.00'])
        ->and(DB::table('audit_logs')->where('action', 'workspace.plus_tax_updated')->count())->toBe(2);

    ($this->put)(['products' => ['mode' => 'none']])->assertOk()->assertJsonPath('products.categories', []);
    expect(($this->marked)())->toBe([]);
});

it('lo que llega de la tienda no borra la marca, y un producto nuevo la lleva si le toca', function () {
    ($this->put)(['products' => ['mode' => 'some', 'categories' => [($this->cat)('10')], 'items' => []]])->assertOk();
    $sync = function (string $id, array $categories, array $more = []): void {
        plusTaxSync($this, $more + ['product_id' => $id, 'type' => 'simple', 'name' => "Producto {$id}", 'price' => '12000', 'currency' => 'COP', 'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => $categories, 'hash' => md5($id)]);
    };
    $sync('A', ['11']);
    $sync('N', ['11']);
    $sync('M', ['20']);
    expect(($this->marked)())->toBe(['A', 'A-S', 'N']);

    // Se movió a una categoría sin IVA: la talla, que la tienda no vuelve a mandar, hace lo mismo. Y una talla nueva sale como su producto.
    $sync('A', ['20']);
    expect(($this->marked)())->toBe(['N']);
    $sync('N-1', [], ['type' => 'variation', 'parent_id' => 'N']);
    expect(($this->marked)())->toBe(['N', 'N-1']);
});

it('los servicios y los paquetes se marcan en la misma pantalla, y salen los que tienen precio', function () {
    [$a, $b] = $this->commerceRun(fn () => [
        BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Asesoría', 'slug' => 'asesoria', 'price' => '80000', 'duration_min' => 30]),
        BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Llamada', 'slug' => 'llamada', 'price' => null, 'duration_min' => 15]),
    ]);
    $pack = $this->commerceRun(fn () => BookingPackage::query()->create(['workspace_id' => $this->ws->id, 'name' => '5 asesorías', 'service_ids' => [$a->id], 'sessions' => 5, 'price' => '350000']));
    $this->actingAs($this->owner)->getJson($this->api)->assertOk()->assertJsonPath('services.*.name', ['Asesoría'])->assertJsonPath('packages.0.plus_tax', false);
    ($this->put)(['services' => [$a->publicId()], 'packages' => [$pack->publicId()]])->assertOk()->assertJsonPath('services.0.plus_tax', true)->assertJsonPath('packages.0.plus_tax', true);
    // Lo que no se manda no se toca, y una lista vacía quita la marca de todos.
    ($this->put)(['services' => []])->assertOk()->assertJsonPath('services.0.plus_tax', false)->assertJsonPath('packages.0.plus_tax', true)->assertJsonPath('products.mode', 'none');
    expect($a->fresh()->price)->toBe('80000.00')->and($b->fresh()->plus_tax)->toBeFalse();
});

it('el buscador encuentra por nombre y no ofrece las tallas; lo que no es del negocio no se guarda', function () {
    $names = fn (string $query): array => $this->actingAs($this->owner)->getJson("{$this->api}/options?{$query}")->assertOk()->json('data.*.name');
    expect($names('type=products&q=cam'))->toBe(['Camisa'])->and($names('type=categories&q=lib'))->toBe(['Libros'])->and($names('type=products&q=%25'))->toBe([]);

    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$site] = $this->connectedSite($other);
    $this->commerceProduct('Z', 'Ajeno', ['10'], [], $site);
    $foreign = Product::query()->withoutGlobalScopes()->where('external_id', 'Z')->firstOrFail()->publicId();
    ($this->put)(['products' => ['mode' => 'some', 'items' => [$foreign, 'cualquiera'], 'categories' => []]])->assertOk()->assertJsonPath('products.items', []);
    ($this->put)(['products' => ['mode' => 'all']])->assertOk();
    expect((bool) DB::table('products')->where('external_id', 'Z')->value('plus_tax'))->toBeFalse();
    ($this->put)(['products' => ['mode' => 'otro']])->assertUnprocessable();
});

it('solo quien administra el negocio cambia sus precios con IVA', function () {
    $member = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($member)->getJson($this->api)->assertForbidden();
    $this->actingAs($member)->putJson($this->api, ['products' => ['mode' => 'all']])->assertForbidden();
    $this->actingAs($member)->getJson("{$this->api}/options?type=products")->assertForbidden();
});

it('el precio se escribe con «+ IVA» al final y no se le suma nada', function () {
    expect(PlusTax::add('$80.000', true))->toBe('$80.000 + IVA')->and(PlusTax::add('$80.000', false))->toBe('$80.000')->and(PlusTax::add('', true))->toBe('')
        ->and(PlusTax::note(false))->toBe([])->and(PlusTax::note(true)['price_note'])->toContain('+ IVA')
        ->and(TemplateFilters::plusTax('80000.00', 'COP', 'es_CO'))->toEndWith('80.000 + IVA')->and(TemplateFilters::plusTax('', 'COP', 'es_CO'))->toBe('');
    $this->commerceRun(fn () => ProductTax::save($this->ws->fresh(), ['mode' => 'all', 'categories' => [], 'items' => []]));
    $card = ProductCards::present($this->ws->id, $this->site->id, DB::table('products')->where('external_id', 'A')->get()->all(), 'COP')[0];
    expect($card['price'])->toBe('10000.00')->and($card['plus_tax'])->toBeTrue();
});
