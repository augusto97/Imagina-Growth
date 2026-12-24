<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\Capture\Http\Public\PublicCapture;

/**
 * Los tonos de la página de una cotización a partir del color del negocio (0.92.0). Se calculan aquí y no con `color-mix`, que no existe en
 * los celulares viejos, y el que se usa para escribir se oscurece (o se aclara, en modo oscuro) hasta que se lee bien.
 */
final class QuotePalette
{
    private const DARK_CARD = '#161c27';

    /** El fondo de la página, fuera de las tarjetas (`layout.blade.php`): ahí también van enlaces. */
    private const PAGE = '#f4f5f7';

    private const DARK_PAGE = '#0d1117';

    /** @return array{accent: string, on: string, ink: string, soft: string, line: string, dark_ink: string, dark_soft: string, dark_line: string} */
    public static function for(string $accent): array
    {
        [$soft, $darkSoft] = [self::mix($accent, '#ffffff', .08), self::mix($accent, self::DARK_CARD, .18)];

        return [
            'accent' => $accent,
            'on' => PublicCapture::readableOn($accent),
            'ink' => self::readable($accent, ['#ffffff', self::PAGE, $soft], '#0f172a'),
            'soft' => $soft,
            'line' => self::mix($accent, '#ffffff', .3),
            'dark_ink' => self::readable($accent, [self::DARK_CARD, self::DARK_PAGE, $darkSoft], '#ffffff'),
            'dark_soft' => $darkSoft,
            'dark_line' => self::mix($accent, self::DARK_CARD, .45),
        ];
    }

    /**
     * El mismo color, acercado de a poco a `$towards` hasta que contrasta 4,5 a 1 con todos los fondos donde va.
     *
     * @param  non-empty-list<string>  $backgrounds
     */
    private static function readable(string $color, array $backgrounds, string $towards): string
    {
        for ($share = 1.0; $share > 0; $share -= .05) {
            $try = self::mix($color, $towards, $share);
            if (min(array_map(fn (string $under): float => self::contrast($try, $under), $backgrounds)) >= 4.5) {
                return $try;
            }
        }

        return $towards;
    }

    private static function mix(string $color, string $with, float $share): string
    {
        [$a, $b] = [self::channels($color), self::channels($with)];

        return sprintf('#%02x%02x%02x', ...array_map(fn (int $x, int $y): int => (int) round($x * $share + $y * (1 - $share)), $a, $b));
    }

    private static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return (max($x, $y) + .05) / (min($x, $y) + .05);
    }

    private static function luminance(string $color): float
    {
        [$r, $g, $b] = array_map(function (int $c): float {
            $c /= 255;

            return $c <= .03928 ? $c / 12.92 : (($c + .055) / 1.055) ** 2.4;
        }, self::channels($color));

        return .2126 * $r + .7152 * $g + .0722 * $b;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function channels(string $color): array
    {
        return [(int) hexdec(substr($color, 1, 2)), (int) hexdec(substr($color, 3, 2)), (int) hexdec(substr($color, 5, 2))];
    }
}
