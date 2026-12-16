<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

/**
 * El inicio de un texto con Liquid para las miniaturas (0.61.0): hasta `max` letras sin dejar una variable `{{ … }}` o
 * una etiqueta `{% … %}` cortada a la mitad (la app la cambiaría por un dato de ejemplo y quedaría «{{ cup»). Si se
 * cortó, termina en «…».
 */
final class LiquidText
{
    public static function clip(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $pos = function (string $needle) use ($cut): int {
            $p = mb_strrpos($cut, $needle);

            return $p === false ? -1 : $p;
        };
        $open = max($pos('{{'), $pos('{%'));
        $close = max($pos('}}'), $pos('%}'));
        if ($open > $close) {
            $cut = mb_substr($cut, 0, $open);
        }

        return rtrim($cut).'…';
    }
}
