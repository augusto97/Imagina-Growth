<?php

use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El carrusel de productos del correo (0.34.0, modulos.md M08; hub/CLAUDE.md §8): el render, la revisión y
 * `GET templates/catalog` solo ven los productos y las categorías del propio espacio de trabajo.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = compact('owner', 'ws');
    }
    // Solo B tiene tienda, con productos, ofertas y categorías propias.
    $site = $this->connectedSite($this->b['ws'], 'tienda-b.co')[0];
    DB::table('product_categories')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->b['ws']->id, 'site_id' => $site->id, 'external_id' => '9',
        'name' => 'Categoría secreta', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('products')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->b['ws']->id, 'site_id' => $site->id, 'external_id' => '1', 'type' => 'simple',
        'name' => 'Producto secreto', 'permalink' => 'https://tienda-b.co/p/1', 'price' => '9000', 'regular_price' => '12000', 'sale_price' => '9000',
        'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => json_encode(['9']), 'content_hash' => md5('1'),
        'created_at' => now(), 'updated_at' => now(),
    ]);
});

function carouselTenancyRender($test, string $body): string
{
    $ws = $test->a['ws'];

    return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $body) {
        $template = Template::query()->create(['workspace_id' => $ws->id, 'name' => 'Carrusel', 'channel' => 'email', 'category' => 'marketing', 'subject' => 'x', 'body_html' => "<body>{$body}</body>"]);

        return app(TemplateRenderer::class)->render($template->publicId(), new RenderContext($ws->fresh(), null))->html;
    });
}

it('el correo de un espacio de trabajo sin tienda nunca muestra los productos de otro', function () {
    $html = carouselTenancyRender($this, '{% for p in catalogo.novedades %}{{ p.nombre }}{% endfor %}{% for p in catalogo.en_oferta %}{{ p.nombre }}{% endfor %}{% for p in catalogo.categoria_9 %}{{ p.nombre }}{% endfor %}{% for p in recomendaciones.mas_vendidos %}{{ p.nombre }}{% endfor %}');

    expect($html)->not->toContain('secreto');
});

it('con tienda propia, una categoría de otro espacio de trabajo da una lista vacía', function () {
    $mine = $this->connectedSite($this->a['ws'], 'tienda-a.co')[0];
    DB::table('products')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->a['ws']->id, 'site_id' => $mine->id, 'external_id' => '1', 'type' => 'simple',
        'name' => 'Producto mío', 'permalink' => 'https://tienda-a.co/p/1', 'price' => '5000', 'stock_status' => 'instock', 'status' => 'publish',
        'category_ids' => json_encode(['9']), 'content_hash' => md5('a1'), 'created_at' => now(), 'updated_at' => now(),
    ]);

    // La categoría 9 solo existe en la tienda de B: en A no hay a qué categoría pertenecer.
    expect(carouselTenancyRender($this, '[{% for p in catalogo.categoria_9 %}{{ p.nombre }}{% endfor %}]'))->toContain('[]')
        ->and(carouselTenancyRender($this, '{% for p in catalogo.novedades %}{{ p.nombre }}{% endfor %}'))->toContain('Producto mío')->not->toContain('secreto');

    $res = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/templates/catalog?list=categoria_9")->assertOk();
    expect($res->json('categories'))->toBe([])
        ->and($res->json('lists'))->toBe(['novedades' => 1, 'en_oferta' => 0])
        ->and($res->json('products'))->toBe([]);
});

it('el editor solo ve el catálogo de su espacio de trabajo y no entra al de otro', function () {
    $res = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/templates/catalog?list=en_oferta")->assertOk();
    expect($res->json('available'))->toBeFalse()
        ->and($res->json('products'))->toBe([])
        ->and(json_encode($res->json()))->not->toContain('secret');

    foreach (['novedades', 'en_oferta', 'categoria_9', 'mas_vendidos'] as $list) {
        $status = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/templates/catalog?list={$list}")->status();
        expect($status)->toBeIn([403, 404]);
    }
});

it('la revisión de la plantilla mira la tienda del propio espacio de trabajo', function () {
    $ws = $this->a['ws'];
    $template = app(CurrentWorkspace::class)->run($ws, fn () => Template::query()->create([
        'workspace_id' => $ws->id, 'name' => 'Carrusel', 'channel' => 'email', 'category' => 'marketing', 'subject' => 'x',
        'body_html' => '<body>{% for p in catalogo.en_oferta %}{{ p.nombre }}{% endfor %}</body>',
    ]));

    expect(array_column(TemplateChecks::run($template, $ws->fresh()), 'code'))->toContain('catalog_no_store');
});
