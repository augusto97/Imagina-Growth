<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Onsite\Support\ReadableColor;

/**
 * El color del negocio en su página de ayuda (0.91.0), de día y de noche, siempre legible: el del botón se deja como es y su texto cambia; el de los
 * enlaces se oscurece o se aclara hasta que se lea (WCAG AA, 4,5:1) sobre el fondo de cada modo. Así un amarillo no deja enlaces invisibles.
 */
final class HelpTheme
{
    /** Los fondos donde van los enlaces, en layout.blade.php. */
    public const LIGHT = '#f1f3f6';

    public const DARK = '#1b212c';

    /** @return array{accent: string, accentFg: string, ink: string, nightAccent: string, nightAccentFg: string, nightInk: string} */
    public static function for(string $accent): array
    {
        $accent = strtolower($accent);
        // De noche, un botón casi negro no se distingue del fondo.
        $night = self::until($accent, '#ffffff', self::DARK, 3.0);

        return [
            'accent' => $accent,
            'accentFg' => ReadableColor::on($accent, '#ffffff'),
            'ink' => self::until($accent, '#0f172a', self::LIGHT, ReadableColor::MIN_RATIO),
            'nightAccent' => $night,
            'nightAccentFg' => ReadableColor::on($night, '#ffffff'),
            'nightInk' => self::until($accent, '#ffffff', self::DARK, ReadableColor::MIN_RATIO),
        ];
    }

    /** El color, llevado hacia `$towards` de a poco hasta que se lea sobre `$on`. */
    private static function until(string $color, string $towards, string $on, float $ratio): string
    {
        for ($step = 0; $step <= 20; $step++) {
            $mixed = self::mix($color, $towards, $step / 20);
            if (ReadableColor::ratio($mixed, $on) >= $ratio) {
                return $mixed;
            }
        }

        return $towards;
    }

    private static function mix(string $from, string $to, float $part): string
    {
        $out = '#';
        for ($i = 1; $i < 7; $i += 2) {
            $a = (int) hexdec(substr($from, $i, 2));
            $out .= sprintf('%02x', (int) round($a + ((int) hexdec(substr($to, $i, 2)) - $a) * $part));
        }

        return $out;
    }
}
