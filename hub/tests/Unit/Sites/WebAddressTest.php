<?php

use App\Domain\Sites\Web\WebAddress;

/*
 * La dirección de una web como la escribe su dueño (0.95.0, docs/diseno/en-cualquier-web.md §2.1): casi nunca viene limpia.
 */

it('la entiende como la escriba', function (string $text, string $url) {
    $read = WebAddress::read($text);

    expect($read->problem)->toBeNull()->and($read->url)->toBe($url);
})->with([
    'solo el dominio' => ['mitienda.com', 'https://mitienda.com'],
    'con mayúsculas' => ['https://MiTienda.com', 'https://mitienda.com'],
    'una página con sus parámetros' => ['www.mitienda.com/productos?x=1', 'https://www.mitienda.com'],
    'sin seguridad' => ['http://mitienda.com/', 'https://mitienda.com'],
    'con espacios alrededor' => ["  mitienda.com \n", 'https://mitienda.com'],
    'el teclado le puso un espacio después del punto' => ['www. mitienda. com', 'https://www.mitienda.com'],
    'punto al final' => ['mitienda.com.', 'https://mitienda.com'],
    'coma al final' => ['mitienda.com,', 'https://mitienda.com'],
    'coma en vez de punto' => ['mitienda,com', 'https://mitienda.com'],
    'dos puntos seguidos' => ['www..mitienda.com', 'https://www.mitienda.com'],
    'falta una barra' => ['https:/mitienda.com', 'https://mitienda.com'],
    'faltan los dos puntos' => ['https//mitienda.com', 'https://mitienda.com'],
    'mal escrito el principio' => ['htps://mitienda.com', 'https://mitienda.com'],
    'dos veces el principio' => ['http://https://mitienda.com', 'https://mitienda.com'],
    'solo las barras' => ['//mitienda.com', 'https://mitienda.com'],
    'entre comillas' => ['«mitienda.com»', 'https://mitienda.com'],
    'entre signos' => ['<https://mitienda.com/>', 'https://mitienda.com'],
    'dentro de una frase' => ['Mi web es https://mitienda.com/inicio, gracias', 'https://mitienda.com'],
    'con una parte de la página' => ['mitienda.com/#contacto', 'https://mitienda.com'],
    'con tilde o eñe' => ['MiPeña.com', 'https://xn--mipea-rta.com'],
    'con otro puerto' => ['mitienda.com:8443/x', 'https://mitienda.com:8443'],
    'con el puerto de siempre' => ['https://mitienda.com:443', 'https://mitienda.com'],
    'subdominio de la plataforma' => ['ropa-demo.myshopify.com/admin', 'https://ropa-demo.myshopify.com'],
    'el panel de Shopify, que dice cuál es la tienda' => ['https://admin.shopify.com/store/ropa-demo/themes?x=1', 'https://ropa-demo.myshopify.com'],
    'una red social con el nombre parecido no es la red social' => ['miinstagram.com', 'https://miinstagram.com'],
    'un país con dos partes' => ['tienda.com.co/inicio', 'https://tienda.com.co'],
]);

it('dice cuál es cuando no es una web propia', function (string $text, string $problem, ?string $where = null) {
    $read = WebAddress::read($text);

    expect($read->problem)->toBe($problem)->and($read->where)->toBe($where)->and($read->url)->toBeNull();
})->with([
    'Instagram' => ['https://www.instagram.com/mitienda/', 'social', 'Instagram'],
    'el usuario de Instagram' => ['@mitienda', 'social', 'Instagram'],
    'Facebook' => ['facebook.com/mitienda', 'social', 'Facebook'],
    'Facebook en el celular' => ['https://m.facebook.com/mitienda', 'social', 'Facebook'],
    'TikTok' => ['tiktok.com/@mitienda', 'social', 'TikTok'],
    'WhatsApp' => ['https://wa.me/573001234567', 'social', 'WhatsApp'],
    'un enlace con varios enlaces' => ['linktr.ee/mitienda', 'social', 'Linktree'],
    'la ficha de Google' => ['https://maps.app.goo.gl/abc', 'social', 'Google Maps'],
    'los mapas de Google' => ['https://www.google.com/maps/place/Mi+Tienda', 'social', 'Google Maps'],
    'Mercado Libre' => ['https://articulo.mercadolibre.com.co/MCO-1-camiseta', 'marketplace', 'Mercado Libre'],
    'Amazon' => ['amazon.com.mx/shops/mitienda', 'marketplace', 'Amazon'],
    'Rappi' => ['www.rappi.com.co/restaurantes/1', 'marketplace', 'Rappi'],
    'el editor de Wix' => ['https://manage.wix.com/dashboard/0000/home', 'editor', 'Wix'],
    'el editor de Webflow' => ['webflow.com/dashboard', 'editor', 'Webflow'],
    'el editor de Squarespace' => ['account.squarespace.com', 'editor', 'Squarespace'],
    'su propio computador' => ['http://localhost:3000', 'private'],
    'una dirección de su red' => ['192.168.1.20', 'private'],
    'una de prueba en su computador' => ['mitienda.local', 'private'],
    'sin terminación' => ['mitienda', 'incomplete'],
    'varias palabras' => ['mi tienda', 'incomplete'],
    'vacía' => ['   ', 'incomplete'],
    'otra cosa' => ['ftp://mitienda.com/archivo', 'incomplete'],
    'un número de teléfono' => ['300 123 4567', 'incomplete'],
]);

it('de un correo sugiere el dominio, si es del negocio', function () {
    expect(WebAddress::read('ventas@mitienda.com')->problem)->toBe('email')
        ->and(WebAddress::read('ventas@mitienda.com')->suggestion)->toBe('mitienda.com')
        ->and(WebAddress::read('mitienda@gmail.com')->suggestion)->toBeNull();
});

it('la de prueba de Wix se reconoce: ahí no se puede pegar código', function () {
    expect(WebAddress::read('usuario.wixsite.com/mi-web')->needsDomain())->toBeTrue()
        ->and(WebAddress::read('consultorio.com')->needsDomain())->toBeFalse();
});

it('la dirección se muestra sin lo que sobra y con sus letras', function () {
    expect(WebAddress::read('https://www.MiTienda.com/x')->label())->toBe('mitienda.com')
        ->and(WebAddress::read('mipeña.com')->label())->toBe('mipeña.com');
});
