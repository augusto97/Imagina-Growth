<?php

use App\Domain\Sites\Web\RecognizeWeb;
use Tests\Support\WebPages;

/*
 * Con qué está hecha una web (0.95.0, docs/diseno/en-cualquier-web.md §2.1), con portadas de ejemplo escritas a mano (`tests/fixtures/webs`).
 */

it('reconoce con qué está hecha', function (string $page, string $platform) {
    $web = WebPages::read($page);

    expect(RecognizeWeb::in($web['body'], $web['headers']))->toBe($platform);
})->with([
    'Shopify' => ['shopify', 'shopify'],
    'Shopify sin abrir' => ['shopify-sin-abrir', 'shopify'],
    'Tiendanube' => ['tiendanube', 'tiendanube'],
    'Wix' => ['wix', 'wix'],
    'Webflow' => ['webflow', 'webflow'],
    'Squarespace' => ['squarespace', 'squarespace'],
    'WordPress' => ['wordpress', 'wordpress'],
    'WooCommerce' => ['woocommerce', 'woocommerce'],
    'un blog de WordPress que habla de Shopify' => ['enganosa-blog-de-wordpress', 'wordpress'],
]);

it('con una sola pista débil no adivina: se elige de una lista', function (string $page) {
    $web = WebPages::read($page);

    expect(RecognizeWeb::in($web['body'], $web['headers']))->toBeNull();
})->with(['a la medida' => 'a-la-medida', 'a la medida con una imagen de Wix' => 'enganosa-imagen-de-wix', 'la página de un firewall' => 'firewall']);

it('cuando las pistas empatan tampoco adivina', function () {
    $html = '<html data-wf-site="1"><head><meta name="generator" content="Webflow"></head><body><script>Shopify.shop = "x.myshopify.com"; Shopify.theme = {};</script></body></html>';

    expect(RecognizeWeb::in($html, []))->toBeNull();
});

it('una tienda de Shopify con su propia página por fuera no se arregla editando el tema', function () {
    expect(RecognizeWeb::in('<html><body><div id="root"></div></body></html>', ['powered-by' => 'Shopify, Hydrogen']))->toBeNull();
});

it('sabe cuándo la web pide una contraseña', function () {
    $closed = WebPages::read('shopify-sin-abrir');
    $open = WebPages::read('shopify');

    expect(RecognizeWeb::asksPassword($closed['body']))->toBeTrue()->and(RecognizeWeb::asksPassword($open['body']))->toBeFalse();
});

it('no se enreda con una página vacía, enorme o mal escrita', function (string $html) {
    expect(RecognizeWeb::in($html, []))->toBeNull();
})->with(['vacía' => [''], 'mal cerrada' => ['<html><head><script>var a = "<'], 'con bytes raros' => ["<html>\xff\xfe\x00<body>"], 'enorme' => [str_repeat('<div class="a">', 60_000)]]);
