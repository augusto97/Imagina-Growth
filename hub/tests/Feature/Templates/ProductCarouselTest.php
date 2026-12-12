<?php

use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Queries\EmailCatalog;
use App\Domain\Templates\Support\TemplateChecks;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El carrusel de productos del correo (0.34.0, revisión de módulos M13, modulos.md M08): `catalogo.novedades`,
 * `catalogo.en_oferta` y `catalogo.categoria_<id>` salen del catálogo del espacio de trabajo al enviar; el editor lo
 * ve con `GET templates/catalog` y la revisión avisa si no hay tienda o la lista está vacía.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->url = "/api/w/{$this->ws->publicId()}/templates/catalog";
});

function carouselSite($test)
{
    return $test->site ??= $test->connectedSite($test->ws)[0];
}

function carouselProduct($test, string $id, string $name, array $extra = []): void
{
    $site = carouselSite($test);
    DB::table('products')->insert($extra + [
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $site->id, 'external_id' => $id, 'type' => 'simple',
        'name' => $name, 'permalink' => "https://tienda.co/p/{$id}", 'image_url' => "https://tienda.co/img/{$id}.jpg", 'price' => '10000',
        'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => json_encode(['12']), 'content_hash' => md5($id),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function carouselCategory($test, string $id, string $name, ?string $parent = null): void
{
    $site = carouselSite($test);
    DB::table('product_categories')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $site->id, 'external_id' => $id,
        'parent_external_id' => $parent, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function carouselRender($test, string $body): string
{
    $template = ($test->in)(fn () => Template::query()->create([
        'workspace_id' => $test->ws->id, 'name' => 'Carrusel', 'channel' => 'email', 'category' => 'marketing', 'subject' => 'Lo nuevo', 'body_html' => "<body>{$body}</body>",
    ]));

    return ($test->in)(fn () => app(TemplateRenderer::class)->render($template->publicId(), new RenderContext($test->ws->fresh(), null)))->html;
}

it('muestra las novedades de la tienda, las más nuevas primero y solo las que se pueden comprar', function () {
    carouselProduct($this, '8', 'Pintura Azul Cielo');
    carouselProduct($this, '15', 'Rodillo <Pro> & Cía');
    carouselProduct($this, '120', 'Brocha fina');
    carouselProduct($this, '200', 'Agotado', ['stock_status' => 'outofstock']);
    carouselProduct($this, '300', 'Borrador', ['status' => 'draft']);
    carouselProduct($this, '400', 'Variación', ['parent_external_id' => '120']);

    $html = carouselRender($this, '{% for p in catalogo.novedades limit: 8 %}[{{ p.nombre }}|{{ p.url }}|{{ p.imagen }}]{% endfor %}');

    // El orden es por el ID de WooCommerce como número (120 antes que 15), y el nombre va escapado en el HTML.
    expect($html)->toContain('[Brocha fina|https://tienda.co/p/120|https://tienda.co/img/120.jpg][Rodillo &lt;Pro&gt; &amp; Cía|https://tienda.co/p/15|https://tienda.co/img/15.jpg][Pintura Azul Cielo|')
        ->not->toContain('Agotado')->not->toContain('Borrador')->not->toContain('Variación');
});

it('muestra los productos en oferta con el precio de antes, el mayor descuento primero', function () {
    carouselProduct($this, '1', 'Sin oferta', ['price' => '50000', 'regular_price' => '50000']);
    carouselProduct($this, '2', 'Diez por ciento', ['price' => '90000', 'regular_price' => '100000', 'sale_price' => '90000']);
    carouselProduct($this, '3', 'Mitad de precio', ['price' => '20000', 'regular_price' => '40000', 'sale_price' => '20000']);
    carouselProduct($this, '4', 'Oferta rara', ['price' => '60000', 'regular_price' => '50000', 'sale_price' => '60000']);

    $html = carouselRender($this, '{% for p in catalogo.en_oferta %}[{{ p.nombre }}: {% if p.en_oferta %}antes {{ p.precio_normal | moneda }}, {% endif %}{{ p.precio | moneda }}]{% endfor %}');

    expect($html)->toContain('[Mitad de precio: antes $ 40.000, $ 20.000][Diez por ciento: antes $ 100.000, $ 90.000]')
        ->not->toContain('Sin oferta')->not->toContain('Oferta rara');
});

it('muestra una categoría con sus subcategorías, los más vendidos primero, y nada de una categoría que no existe', function () {
    carouselCategory($this, '9', 'Herramientas');
    carouselCategory($this, '10', 'Martillos', '9');
    carouselCategory($this, '12', 'Pinturas');
    carouselProduct($this, '1', 'Destornillador', ['category_ids' => json_encode([9]), 'purchases_90d' => 3]);
    carouselProduct($this, '2', 'Martillo de uña', ['category_ids' => json_encode(['10']), 'purchases_90d' => 7]);
    carouselProduct($this, '3', 'Pintura Azul', ['category_ids' => json_encode(['12']), 'purchases_90d' => 50]);

    expect(carouselRender($this, '{% for p in catalogo.categoria_9 %}[{{ p.nombre }}]{% endfor %}'))->toContain('[Martillo de uña][Destornillador]')->not->toContain('Pintura')
        ->and(carouselRender($this, '{% for p in catalogo.categoria_777 %}[{{ p.nombre }}]{% endfor %}|'))->toContain('<body>|</body>');
});

it('sin tienda conectada el carrusel sale vacío y la revisión lo avisa', function () {
    $template = ($this->in)(fn () => Template::query()->create([
        'workspace_id' => $this->ws->id, 'name' => 'Carrusel', 'channel' => 'email', 'category' => 'marketing', 'subject' => 'Lo nuevo',
        'body_html' => '<body>{% for p in catalogo.novedades limit: 8 %}[{{ p.nombre }}]{% endfor %}</body>',
    ]));
    $codes = fn () => array_column(TemplateChecks::run($template->fresh(), $this->ws->fresh()), 'code');

    expect(carouselRender($this, '{% for p in catalogo.novedades %}[{{ p.nombre }}]{% endfor %}|'))->toContain('<body>|</body>')
        ->and($codes())->toContain('catalog_no_store')->not->toContain('catalog_empty');

    // Con tienda pero sin productos: un solo aviso de lista vacía; con productos, ninguno.
    carouselSite($this);
    expect($codes())->toContain('catalog_empty')->not->toContain('catalog_no_store');
    carouselProduct($this, '1', 'Pintura Azul');
    expect($codes())->not->toContain('catalog_empty')->not->toContain('catalog_no_store');
});

it('las recomendaciones siguen saliendo con la misma tarjeta', function () {
    carouselProduct($this, '1', 'Pintura Azul', ['purchases_90d' => 9, 'regular_price' => '12000', 'sale_price' => '10000']);

    expect(carouselRender($this, '{% for p in recomendaciones.mas_vendidos limit: 1 %}{{ p.nombre }} {{ p.precio | moneda }} {{ p.en_oferta }}{% endfor %}'))
        ->toContain('Pintura Azul $ 10.000 true');
});

it('el editor ve cuántos productos tiene cada lista, las categorías y una muestra de la elegida', function () {
    carouselCategory($this, '9', 'Herramientas &amp; más');
    carouselCategory($this, '12', 'Pinturas');
    carouselCategory($this, '30', 'Sin productos');
    carouselProduct($this, '1', 'Pintura Azul');
    carouselProduct($this, '2', 'Pintura Roja', ['regular_price' => '12000', 'sale_price' => '9000', 'price' => '9000']);
    carouselProduct($this, '3', 'Martillo', ['category_ids' => json_encode(['9'])]);

    $res = $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    expect($res->json('available'))->toBeTrue()
        ->and($res->json('list'))->toBe('novedades')
        ->and($res->json('lists'))->toBe(['novedades' => 3, 'en_oferta' => 1])
        ->and($res->json('categories'))->toBe([['id' => '12', 'name' => 'Pinturas', 'count' => 2], ['id' => '9', 'name' => 'Herramientas & más', 'count' => 1]])
        ->and(array_column($res->json('products'), 'name'))->toBe(['Martillo', 'Pintura Roja', 'Pintura Azul']);

    $sale = $this->actingAs($this->owner)->getJson("{$this->url}?list=en_oferta")->assertOk()->json('products');
    expect($sale)->toHaveCount(1)
        ->and($sale[0])->toMatchArray(['id' => '2', 'name' => 'Pintura Roja', 'price' => '9000.00', 'regular_price' => '12000.00', 'on_sale' => true, 'url' => 'https://tienda.co/p/2']);

    expect(array_column($this->actingAs($this->owner)->getJson("{$this->url}?list=categoria_9")->assertOk()->json('products'), 'name'))->toBe(['Martillo'])
        ->and($this->actingAs($this->owner)->getJson("{$this->url}?list=mas_vendidos")->assertOk()->json('products'))->not->toBe([]);
});

it('el editor rechaza una lista que no existe y sin tienda dice que no está disponible', function () {
    $this->actingAs($this->owner)->getJson("{$this->url}?list=catalogo.novedades")->assertUnprocessable()->assertJsonValidationErrors('list');
    $this->actingAs($this->owner)->getJson("{$this->url}?list=categoria_1%27%20OR%201")->assertUnprocessable();

    $res = $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    expect($res->json('available'))->toBeFalse()
        ->and($res->json('products'))->toBe([])
        ->and($res->json('categories'))->toBe([])
        ->and(EmailCatalog::isList('categoria_9'))->toBeTrue()
        ->and(EmailCatalog::isList('categoria_'))->toBeFalse()
        ->and(EmailCatalog::isList('todo'))->toBeFalse();
});
