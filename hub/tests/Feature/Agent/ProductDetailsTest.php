<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Ingest\Pipeline\PiiSanitizer;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * De qué está hecho y para qué sirve cada producto (0.80.0, eventos v22): llega con el catálogo, el agente lo lee y lo busca.
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->reviewsSetUp();
    $this->details = function (array $props, int $version = 22, int $minutes = 1): void {
        $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'catalog.product_upserted', $props + ['product_id' => '91', 'type' => 'simple', 'name' => 'Rodillo profesional',
            'price' => '30000.00', 'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => ['15'], 'hash' => bin2hex(random_bytes(16))],
            ['schema_version' => $version, 'occurred_at' => now()->addMinutes($minutes)->toIso8601String()])])->assertSuccessful();
        $this->runWorker();
    };
    $this->tool = fn (string $name, array $in) => $this->reviewsInWs(fn () => (collect(app(AgentToolbox::class)->for(new AgentRun($this->ws, AgentSettings::current($this->ws->id), $this->site, null, null, true)))
        ->firstWhere('name', $name)->handler)($in));
    $this->ids = fn (string $query) => array_column(($this->tool)('search_products', ['query' => $query])['products'], 'product_id');
});

it('guarda la ficha y el agente encuentra el producto por su material, su uso o su etiqueta', function () {
    expect(($this->ids)('algo de microfibra'))->toBe([]);
    ($this->details)(['short_description' => 'Cubre rápido sin gotear.', 'description' => "Ideal para paredes interiores.\nSe lava con agua.",
        'attributes' => [['name' => 'Material', 'values' => ['Microfibra', 'Algodón']], ['name' => 'Ancho', 'values' => ['23 cm']]], 'tags' => ['Hazlo tú mismo']]);

    $row = $this->reviewsInWs(fn () => Product::query()->where('external_id', '91')->firstOrFail());
    expect($row->getAttribute('specs'))->toBe("Material: Microfibra, Algodón\nAncho: 23 cm")->and($row->getAttribute('tags'))->toBe('Hazlo tú mismo');

    // Sin tildes también, mezclando el nombre con el material, y aunque una palabra no esté en ninguna parte.
    foreach (['microfibra', 'rodillo de algodon', 'paredes interiores', 'hazlo tu mismo', 'algo economico de microfibra'] as $query) {
        expect(($this->ids)($query))->toBe(['91'], $query);
    }
    // Lo que coincide por el nombre va antes: la ficha solo cuenta cuando el nombre no alcanza.
    expect(($this->ids)('pintura'))->toBe(['88']);
    $product = ($this->tool)('search_products', ['query' => 'microfibra'])['products'][0];
    expect($product['description'])->toBe('Cubre rápido sin gotear.')->and($product['specs'])->toContain('Material: Microfibra')->and($product['price'])->toBe('30000');

    // Un plugin anterior no trae estos campos y no los borra; uno nuevo que los manda vacíos, sí.
    ($this->details)([], 19, 2);
    expect(($this->ids)('microfibra'))->toBe(['91']);
    ($this->details)(['short_description' => null, 'description' => null, 'attributes' => [], 'tags' => []], 22, 3);
    expect(($this->ids)('microfibra'))->toBe([]);
});

it('get_product suma la ficha al precio en vivo de la tienda', function () {
    ($this->details)(['short_description' => 'Cubre rápido.', 'description' => 'Antes costaba $50.000.', 'attributes' => [['name' => 'Material', 'values' => ['Microfibra']]], 'tags' => ['Hogar']]);
    Http::fake(['tienda.co/*' => Http::response(['ok' => true, 'data' => ['products' => [['id' => '91', 'name' => 'Rodillo profesional', 'price' => '28000.00', 'stock_status' => 'instock', 'stock_qty' => 4]]]])]);
    $product = ($this->tool)('get_product', ['product_id' => '91', 'search' => null])['products'][0];
    expect($product['price'])->toBe('28000.00')->and($product['stock_qty'])->toBe(4)
        ->and($product['description'])->toBe("Cubre rápido.\nAntes costaba $50.000.")->and($product['specs'])->toBe('Material: Microfibra')->and($product['tags'])->toBe('Hogar');
});

it('los textos de la ficha no van a ClickHouse', function () {
    $clean = (new PiiSanitizer)->clean('catalog.product_upserted', ['product_id' => '91', 'name' => 'Rodillo', 'short_description' => 'x', 'description' => 'y', 'attributes' => [], 'tags' => ['z']]);
    expect($clean)->toBe(['product_id' => '91', 'name' => 'Rodillo']);
});
