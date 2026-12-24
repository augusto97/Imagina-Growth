<?php

use App\Domain\Intelligence\Ai\Copilot\Support\WhatsAppTemplateRules;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WithoutCoupon;

/*
 * El mismo mensaje sin el cupón (0.94.0, docs/diseno/reglas-y-ritmo.md §6): se quita lo que habla del cupón, el descuento y su fecha, y lo
 * demás queda igual. Es lo que se propone para quien compra sin descuento, y con lo que sale un paso de una automatización.
 */

const NAME_VAR = "{{ contacto.nombre | default: 'hola' }}";

it('quita la frase del cupón y deja lo demás como estaba', function (string $text, string $expected) {
    expect(WithoutCoupon::text($text))->toBe($expected);
})->with([
    'una frase aparte' => ['Hola '.NAME_VAR.", te extrañamos en {{ tienda.nombre }}. Vuelve con {{ cupon.descuento | default: 'un descuento' }} usando el cupón {{ cupon.codigo }} en tu próxima compra.",
        'Hola '.NAME_VAR.', te extrañamos en {{ tienda.nombre }}.'],
    'en la mitad de una frase' => ['Hola '.NAME_VAR.", tu carrito de {{ tienda.nombre }} sigue esperando y ahora tiene {{ cupon.descuento | default: 'un descuento' }} con el cupón {{ cupon.codigo }}. El cupón vence pronto.",
        'Hola '.NAME_VAR.', tu carrito de {{ tienda.nombre }} sigue esperando.'],
    'la que la acompaña' => ['Para que te animes, te dejamos un descuento. Es solo para ti y vence pronto. Llegaron los colores nuevos.', 'Llegaron los colores nuevos.'],
    'con su fecha en una condición' => ['Llegó la temporada. Usa {{ cupon.codigo }}{% if cupon.vence != "" %} antes del {{ cupon.vence | fecha }}{% endif %}. ¡Te esperamos!', 'Llegó la temporada. ¡Te esperamos!'],
    'el saludo se queda' => ['Hola '.NAME_VAR.', usa tu cupón {{ cupon.codigo }} hoy. Gracias por tu compra.', 'Hola '.NAME_VAR.'. Gracias por tu compra.'],
    'un porcentaje' => ['Este viernes abrimos hasta tarde. 20 % en toda la tienda.', 'Este viernes abrimos hasta tarde.'],
    'lo que no es del cupón se queda' => ['Camisas 100 % algodón. Usa tu código {{ cupon.codigo }}.', 'Camisas 100 % algodón.'],
    'los párrafos' => ["Hola.\n\nTu cupón: {{ cupon.codigo }}\n\nTe esperamos en la tienda.", "Hola.\n\nTe esperamos en la tienda."],
    'sin cupón no cambia nada' => ["  Hola {{ contacto.nombre }},\n llegaron los colores.  ", "  Hola {{ contacto.nombre }},\n llegaron los colores.  "],
    'solo habla del cupón' => ['Tu cupón es {{ cupon.codigo }} y vence el {{ cupon.vence | fecha }}.', ''],
]);

it('las condiciones del cupón se resuelven como si no hubiera', function () {
    expect(WithoutCoupon::text('Hola. {% if cupon.codigo != "" %}Usa {{ cupon.codigo }}.{% else %}Llegaron los colores.{% endif %} Adiós.'))->toBe('Hola. Llegaron los colores. Adiós.')
        ->and(WithoutCoupon::text('Hola. {% unless cupon.codigo %}Sin cupón no pasa nada.{% endunless %} {% if contacto.ciudad %}Vamos a {{ contacto.ciudad }}.{% endif %} Tu cupón: {{ cupon.codigo }}'))
        ->toBe('Hola. {% if contacto.ciudad %}Vamos a {{ contacto.ciudad }}.{% endif %}');
});

it('en un correo se va el bloque del cupón entero y el botón cambia de texto, sin dañar lo demás', function () {
    $html = '<div class="todo"><div class="franja"><table><tbody><tr><td><div>Hola <b>{{ contacto.nombre }}</b>. Llegaron los colores. Te dejamos un <b>descuento</b> que vence pronto.</div></td></tr></tbody></table></div>'
        .'<!--[if mso]><table><tr><td><![endif]--><div class="franja"><table><tbody><tr><td style="border:2px dashed #111"><table><tbody><tr><td><div>Tu código</div></td></tr><tr><td><div>{{ cupon.codigo }}</div></td></tr>'
        .'<tr><td><div>{{ cupon.descuento }} de descuento{% if cupon.vence != "" %} · vence el {{ cupon.vence | fecha }}{% endif %}</div></td></tr></tbody></table></td></tr></tbody></table></div><!--[if mso]></td></tr></table><![endif]-->'
        .'<div class="franja"><table><tbody><tr><td><a href="{{ tienda.url }}?coupon={{ cupon.codigo }}&utm=1">Usar mi cupón</a></td></tr></tbody></table></div>'
        .'<div class="franja"><a href="{{ enlaces.baja }}">Darte de baja</a></div></div>';
    expect(WithoutCoupon::markup($html))->toBe('<div class="todo"><div class="franja"><table><tbody><tr><td><div>Hola <b>{{ contacto.nombre }}</b>. Llegaron los colores.</div></td></tr></tbody></table></div>'
        .'<!--[if mso]><table><tr><td><![endif]--><!--[if mso]></td></tr></table><![endif]-->'
        .'<div class="franja"><table><tbody><tr><td><a href="{{ tienda.url }}?utm=1">Conocer más</a></td></tr></tbody></table></div>'
        .'<div class="franja"><a href="{{ enlaces.baja }}">Darte de baja</a></div></div>');
});

it('si el correo solo hablaba del cupón queda un texto corto, no uno vacío', function () {
    $mjml = '<mjml><mj-body><mj-section><mj-column><mj-text>Tu cupón: {{ cupon.codigo }}</mj-text><mj-button href="{{ tienda.url }}">Usar mi descuento</mj-button></mj-column></mj-section>'
        .'<mj-section><mj-column><mj-text>Recibes este correo de {{ tienda.nombre }}. <a href="{{ enlaces.baja }}">Darte de baja</a></mj-text></mj-column></mj-section></mj-body></mjml>';
    expect(WithoutCoupon::markup($mjml))->toContain('<mj-text>'.WithoutCoupon::closing().'</mj-text><mj-button href="{{ tienda.url }}">Conocer más</mj-button>')->toContain('{{ enlaces.baja }}');
});

it('los mensajes con cupón de la biblioteca quedan sin rastro de él, completos y listos para revisar', function () {
    $seen = 0;
    foreach (TemplateLibrary::keys() as $key) {
        $attributes = TemplateLibrary::attributes($key);
        if (! str_contains((string) json_encode($attributes), 'cupon.codigo')) {
            continue;
        }
        $seen++;
        $plain = WithoutCoupon::message(new Template($attributes + ['category' => 'marketing']));
        $all = implode("\n", array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v, $plain));
        expect($all)->not->toContain('cupon.', $key)->and(WithoutCoupon::talks($all))->toBeFalse($key);
        if ($attributes['channel'] === 'whatsapp') {
            expect(WhatsAppTemplateRules::check(WhatsAppLibrary::compile(['key' => $key], (string) $plain['body_text'])['body']))->toBe([], $key)
                ->and($plain['wa_template_id'])->toBeNull()->and($plain['wa_compose'])->toHaveKeys(['footer', 'buttons']);
        } elseif ($attributes['channel'] === 'sms') {
            expect($plain['body_text'])->toContain('Responde BAJA');
        } else {
            expect(trim((string) $plain['subject']))->not->toBe('')->and($plain['editor_state'])->toBeNull();
            foreach (['body_mjml', 'body_html'] as $body) {
                expect($plain[$body])->toContain('enlaces.baja');
                foreach (['tr', 'td', 'table', 'tbody', 'div', 'mj-section', 'mj-column', 'mj-text', 'mj-button'] as $tag) {
                    expect(preg_match_all('/<'.$tag.'\b[^>]*(?<!\/)>/', $plain[$body]))->toBe(preg_match_all('/<\/'.$tag.'>/', $plain[$body]), "$key $body <$tag>");
                }
                foreach (['if' => 'endif', 'for' => 'endfor'] as $open => $close) {
                    expect(preg_match_all('/\{%-?\s*'.$open.'\b/', $plain[$body]))->toBe(preg_match_all('/\{%-?\s*'.$close.'\b/', $plain[$body]), "$key $body $open");
                }
            }
        }
    }
    expect($seen)->toBeGreaterThan(9);
});

it('un producto para regalar no es el regalo que se prometía', function () {
    expect(WithoutCoupon::text('El regalo ideal para mamá está en {{ tienda.nombre }}. Un detalle para celebrar tu compra. Usa {{ cupon.codigo }}.'))
        ->toBe('El regalo ideal para mamá está en {{ tienda.nombre }}.');
});

it('la baja y el enlace no se van con la frase del cupón', function (string $text, string $expected) {
    expect(WithoutCoupon::text($text))->toBe($expected);
})->with([
    'en la misma frase' => ['{{ tienda.nombre }}: usa {{ cupon.codigo }} hoy en {{ tienda.url }}, responde BAJA para no recibir mas.', '{{ tienda.nombre }}: {{ tienda.url }} Responde BAJA para no recibir mas.'],
    'sin punto antes' => ['{{ tienda.nombre }}: te extranamos. 20% con {{ cupon.codigo }} {{ tienda.url }} Responde BAJA para no recibir mas', '{{ tienda.nombre }}: te extranamos. {{ tienda.url }} Responde BAJA para no recibir mas'],
]);

it('con envío gratis tampoco se promete el envío', function () {
    $text = 'Llegó la temporada. Tienes envío gratis hasta el viernes. Usa {{ cupon.codigo }}.';
    expect(WithoutCoupon::text($text, true))->toBe('Llegó la temporada.')->and(WithoutCoupon::text($text))->toContain('envío gratis');
});
