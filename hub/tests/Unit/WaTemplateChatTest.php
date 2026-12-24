<?php

use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\LinkRewriter;
use App\Domain\Messaging\Support\WaTemplateChat;
use App\Domain\Messaging\Support\WaTemplateText;
use App\Domain\Messaging\Support\WhatsAppInteractive;

/*
 * Una plantilla de WhatsApp como mensaje del chat (0.93.0, docs/diseno/reglas-y-ritmo.md §7): qué cabe y qué no.
 */

const CHAT_BODY = ['type' => 'BODY', 'text' => 'Hola {{nombre}}, tu pedido {{pedido}} ya salió.'];
const CHAT_DATA = [['type' => 'body', 'parameters' => [['type' => 'text', 'parameter_name' => 'nombre', 'text' => 'Ana'], ['type' => 'text', 'parameter_name' => 'pedido', 'text' => '1045']]]];

function chatOf(array $template, array $components = CHAT_DATA): ?array
{
    return WaTemplateChat::of($template, $components, new LinkRewriter('1', '01MSG', null));
}

it('las variables con nombre se llenan, en el mensaje del chat y en la plantilla escrita como texto', function () {
    expect(chatOf([CHAT_BODY])['text'] ?? null)->toBe('Hola Ana, tu pedido 1045 ya salió.');
    // Antes salía «Hola {{nombre}}…» por un WhatsApp no oficial.
    $template = (new WaTemplate)->forceFill(['components' => [CHAT_BODY, ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Rastrear', 'url' => 'https://envios.co/{{1}}']]]]]);
    $text = WaTemplateText::compose($template, [...CHAT_DATA, ['type' => 'button', 'sub_type' => 'url', 'index' => 0, 'parameters' => [['type' => 'text', 'text' => 'G$1']]]]);
    expect($text)->toBe("Hola Ana, tu pedido 1045 ya salió.\n\nRastrear: https://envios.co/G\$1");
});

it('dice si una plantilla puede salir como mensaje del chat', function (bool $fits, array $parts) {
    expect(WaTemplateChat::fits([CHAT_BODY, ...$parts]))->toBe($fits);
})->with([
    'solo texto' => [true, [['type' => 'FOOTER', 'text' => 'Pinturas La 14']]],
    'foto y enlace' => [true, [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver', 'url' => 'https://a.co']]]]],
    'tres respuestas' => [true, [['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí'], ['type' => 'QUICK_REPLY', 'text' => 'No'], ['type' => 'QUICK_REPLY', 'text' => 'Otro día']]]]],
    'respuestas repetidas' => [false, [['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí'], ['type' => 'QUICK_REPLY', 'text' => 'Sí']]]]],
    'ubicación' => [false, [['type' => 'HEADER', 'format' => 'LOCATION']]],
    'formulario' => [false, [['type' => 'BUTTONS', 'buttons' => [['type' => 'FLOW', 'text' => 'Agendar']]]]],
    'catálogo' => [false, [['type' => 'BUTTONS', 'buttons' => [['type' => 'CATALOG', 'text' => 'Ver catálogo']]]]],
    'carrusel' => [false, [['type' => 'CAROUSEL', 'cards' => []]]],
    'oferta con reloj' => [false, [['type' => 'LIMITED_TIME_OFFER', 'limited_time_offer' => ['text' => 'Hoy']]]],
    'permiso para llamar' => [false, [['type' => 'CALL_PERMISSION_REQUEST']]],
]);

it('con los datos de la persona puede dejar de caber, y uno que falta no sale a medias', function () {
    $buttons = ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí']]];
    $long = [['type' => 'body', 'parameters' => [['type' => 'text', 'parameter_name' => 'nombre', 'text' => str_repeat('a', 1010)], ['type' => 'text', 'parameter_name' => 'pedido', 'text' => '1']]]];
    expect(chatOf([CHAT_BODY, $buttons], $long))->toBeNull()
        ->and(chatOf([CHAT_BODY], $long))->not->toBeNull() // sin botones caben 4.096
        ->and(chatOf([CHAT_BODY], [['type' => 'body', 'parameters' => [['type' => 'text', 'parameter_name' => 'nombre', 'text' => 'Ana']]]]))->toBeNull()
        ->and(chatOf([CHAT_BODY, ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver', 'url' => 'https://a.co/{{1}}']]]]))->toBeNull()
        // La foto tiene que ser una dirección que Meta pueda abrir.
        ->and(chatOf([['type' => 'HEADER', 'format' => 'IMAGE'], CHAT_BODY], [['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => 'http://a.co/f.jpg']]]], ...CHAT_DATA]))->toBeNull();
});

it('un botón de enlace es un mensaje interactivo de WhatsApp', function () {
    $link = WhatsAppInteractive::withHeader(WhatsAppInteractive::link('Mira tu pedido', 'Rastrear', 'https://a.co/x', 'Pinturas'), 'Tu envío');
    expect($link)->toBe(['type' => 'cta_url', 'header' => ['type' => 'text', 'text' => 'Tu envío'], 'body' => ['text' => 'Mira tu pedido'], 'footer' => ['text' => 'Pinturas'],
        'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => 'Rastrear', 'url' => 'https://a.co/x']]])
        ->and(WhatsAppInteractive::valid($link))->toBeTrue()
        ->and(WhatsAppInteractive::asText($link))->toBe("Mira tu pedido\nRastrear: https://a.co/x")
        ->and(fn () => WhatsAppInteractive::link('Hola', 'Ver', 'mailto:a@a.co'))->toThrow(InvalidArgumentException::class);
});
