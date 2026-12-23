<?php

use App\Domain\Messaging\Support\LongText;

/*
 * Un texto que no cabe en un mensaje del canal, en partes (0.84.0): se corta donde lo cortaría una persona (párrafo, renglón,
 * frase, palabra), nunca a media letra ni a medio enlace, y no se pierde nada.
 */
it('lo que cabe queda igual y lo vacío es una parte vacía', function () {
    expect(LongText::parts('  Hola, Ana  ', 100))->toBe(['Hola, Ana'])->and(LongText::parts('', 100))->toBe([''])
        ->and(LongText::parts(str_repeat('ñ', 499), 999, true))->toHaveCount(1);
});

it('corta primero en un párrafo, después en un renglón, una frase o una palabra', function () {
    expect(LongText::parts("Uno dos tres. Cuatro cinco.\n\nSeis siete ocho nueve", 40))->toBe(['Uno dos tres. Cuatro cinco.', 'Seis siete ocho nueve'])
        ->and(LongText::parts("- Limpieza facial\n- Hidratación\n- Masaje de una hora", 40))->toBe(["- Limpieza facial\n- Hidratación", '- Masaje de una hora'])
        ->and(LongText::parts('El envío tarda dos días. Te lo llevamos hasta la puerta de tu casa.', 40))->toBe(['El envío tarda dos días.', 'Te lo llevamos hasta la puerta de tu', 'casa.'])
        ->and(LongText::parts('una palabra tras otra sin puntos', 12))->toBe(['una palabra', 'tras otra', 'sin puntos']);
});

it('no deja una primera parte muy corta por cortar en un párrafo de arriba', function () {
    $parts = LongText::parts("Hola\n\n".trim(str_repeat('palabra ', 20)), 60);
    expect(mb_strlen($parts[0]))->toBeGreaterThan(30);
});

it('no parte un enlace ni una letra, y juntas dicen lo mismo', function () {
    $url = 'https://tienda.test/producto/aceite-de-coco-organico-500-ml';
    $parts = LongText::parts('Mira este, que es el que más nos piden: '.$url.' y si te gusta te lo apartamos.', 70);
    expect(collect($parts)->contains(fn ($p) => str_contains($p, $url)))->toBeTrue();

    $text = trim(str_repeat('La limpieza facial incluye extracción, mascarilla e hidratación según tu piel 😊. ', 40));
    foreach ([[999, true], [160, false], [37, true]] as [$max, $bytes]) {
        $parts = LongText::parts($text, $max, $bytes);
        foreach ($parts as $part) {
            expect($bytes ? strlen($part) : mb_strlen($part))->toBeLessThanOrEqual($max)->and(mb_check_encoding($part, 'UTF-8'))->toBeTrue()->and($part)->not->toBe('');
        }
        expect(preg_replace('/\s+/u', ' ', implode(' ', $parts)))->toBe($text);
    }
    // Sin espacios no hay dónde: se corta en una letra.
    expect(LongText::parts(str_repeat('ñ', 1200), 999, true))->toBe([str_repeat('ñ', 499), str_repeat('ñ', 499), str_repeat('ñ', 202)]);
});
