<?php

use App\Domain\Onsite\Support\ReadableColor;

it('mide el contraste como WCAG', function () {
    expect(round(ReadableColor::ratio('#000000', '#FFFFFF'), 2))->toBe(21.0)
        ->and(round(ReadableColor::ratio('#FFFFFF', '#FFFFFF'), 2))->toBe(1.0)
        ->and(round(ReadableColor::ratio('#4F46E5', '#FFFFFF'), 1))->toBe(6.3)
        ->and(ReadableColor::luminance('amarillo'))->toBeNull()
        ->and(ReadableColor::ratio('#fff', '#000000'))->toBe(1.0);
});

it('deja el texto pedido si se lee y si no da uno que sí (4,5:1)', function (string $bg, string $text, string $expected) {
    $out = ReadableColor::on($bg, $text);

    expect($out)->toBe($expected);
    if (ReadableColor::luminance($bg) !== null) {
        expect(ReadableColor::ratio($bg, $out))->toBeGreaterThanOrEqual(ReadableColor::MIN_RATIO);
    }
})->with([
    'índigo con blanco' => ['#4F46E5', '#FFFFFF', '#FFFFFF'],
    'amarillo con blanco' => ['#FACC15', '#FFFFFF', '#111827'],
    'amarillo con su texto oscuro' => ['#FACC15', '#111827', '#111827'],
    'verde claro con blanco' => ['#22C55E', '#FFFFFF', '#111827'],
    'negro con negro' => ['#000000', '#111111', '#FFFFFF'],
    'blanco con blanco' => ['#FFFFFF', '#FFFFFF', '#111827'],
    'gris medio' => ['#767676', '#777777', '#FFFFFF'],
    'formato que no conoce' => ['rojo', '#FFFFFF', '#FFFFFF'],
]);
