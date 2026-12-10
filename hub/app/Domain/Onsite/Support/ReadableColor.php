<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

/**
 * Texto legible sobre un fondo (WCAG 2.x, contraste ≥ 4,5:1). Los widgets del sitio (barra, popup, teaser) reciben de
 * aquí el color del texto y el del texto del botón, así un acento amarillo con texto blanco sale con texto oscuro sin
 * que el navegador tenga que calcularlo (los paquetes tienen límite de peso). Solo `#RRGGBB`: es lo que guarda el
 * validador del tema; con otro formato el color pedido pasa tal cual.
 */
final class ReadableColor
{
    public const MIN_RATIO = 4.5;

    /** El color pedido si se lee sobre `$background`; si no, el primero que se lea entre gris oscuro, blanco y negro. */
    public static function on(string $background, string $text): string
    {
        if (self::luminance($background) === null || self::luminance($text) === null) {
            return $text;
        }
        foreach ([$text, '#111827', '#FFFFFF'] as $candidate) {
            if (self::ratio($background, $candidate) >= self::MIN_RATIO) {
                return $candidate;
            }
        }

        return '#000000';
    }

    /** Contraste entre dos colores `#RRGGBB` (1 a 21); 1 si alguno no lo es. */
    public static function ratio(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        if ($la === null || $lb === null) {
            return 1.0;
        }

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** Luminancia relativa de un `#RRGGBB`, o `null` si el valor no lo es. */
    public static function luminance(string $hex): ?float
    {
        if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m) !== 1) {
            return null;
        }
        $channel = static function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($m[1]) + 0.7152 * $channel($m[2]) + 0.0722 * $channel($m[3]);
    }
}
