<?php

use App\Domain\Commerce\Support\ProductPage;

/*
 * Qué producto es una página (0.95.0, docs/diseno/en-cualquier-web.md §4): una tienda sin nuestro plugin no dice el ID, pero el archivo de
 * productos trae la dirección de cada uno. Las dos se comparan sin lo que cambia de una visita a otra.
 */

it('la misma página se reconoce aunque llegue por otro lado', function (string $url) {
    expect(ProductPage::key($url))->toBe(ProductPage::key('https://mitienda.com/products/camiseta-lino'));
})->with([
    'con www y barra al final' => 'https://www.mitienda.com/products/camiseta-lino/',
    'con la variante' => 'https://mitienda.com/products/camiseta-lino?variant=42561',
    'desde una colección' => 'https://mitienda.com/collections/novedades/products/camiseta-lino',
    'en otro idioma' => 'https://mitienda.com/es-co/products/camiseta-lino',
    'desde un anuncio' => 'https://mitienda.com/products/camiseta-lino?utm_source=ig&fbclid=abc&srsltid=x#fotos',
    'con el dominio que da la plataforma' => 'https://mitienda.myshopify.com/products/camiseta-lino',
    'con mayúsculas' => 'https://MiTienda.com/Products/Camiseta-Lino',
    'sin https' => 'http://mitienda.com/products/camiseta-lino',
]);

it('las tildes escritas de dos formas son la misma dirección', function () {
    expect(ProductPage::key('https://mitienda.com/productos/camis%C3%A9ta/'))->toBe(ProductPage::key('https://mitienda.com/productos/camiséta'));
});

it('otro producto es otra página', function () {
    expect(ProductPage::key('https://mitienda.com/products/camiseta-algodon'))->not->toBe(ProductPage::key('https://mitienda.com/products/camiseta-lino'));
});

it('una web a la medida que pone el producto en la consulta', function () {
    $one = ProductPage::key('https://web.com/producto.php?id=88&utm_source=ig');

    expect($one)->toBe(ProductPage::key('https://web.com/producto.php?id=88'))
        ->and($one)->not->toBe(ProductPage::key('https://web.com/producto.php?id=89'))
        ->and(ProductPage::key('https://web.com/ver?ref=ana&producto=12&color=rojo'))->toBe(ProductPage::key('https://web.com/ver?color=rojo&producto=12'))
        ->and(ProductPage::key('https://web.com/index.php?page=camiseta'))->not->toBe(ProductPage::key('https://web.com/index.php?page=gorra'));
});

it('la portada, lo que no es una dirección y una página sin producto no se confunden con uno', function (?string $url) {
    expect(ProductPage::key($url))->toBeNull();
})->with([null, '', 'https://mitienda.com', 'https://mitienda.com/?utm_source=ig', 'mitienda.com/products/x', 'javascript:alert(1)', 'https://mitienda.com/'.str_repeat('a', 3000)]);
