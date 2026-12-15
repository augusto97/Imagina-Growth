<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Support;

use App\Domain\Loyalty\Models\LoyaltyProgram;

/**
 * El nombre de los puntos según la cantidad (0.59.0): «1 punto» y no «1 Puntos». El negocio da el nombre en plural
 * (`currency_name`) y, si quiere, el singular (`currency_singular`); sin él se sugiere con una regla sencilla del
 * español. La SPA repite la regla en `features/loyalty/pointsName.ts` y las dos leen
 * `tests/fixtures/loyalty/singular.json`: un cambio en una sin la otra rompe las pruebas.
 */
final class PointsName
{
    public const MAX = 60;

    /** Artículos y posesivos que no siguen la regla. */
    private const WORDS = ['mis' => 'mi', 'tus' => 'tu', 'sus' => 'su', 'los' => 'el', 'unos' => 'un', 'vales' => 'vale'];

    /** Desde aquí el resto del nombre queda igual («Puntos de Oro» → «Punto de Oro»). */
    private const STOP = ['de', 'del', 'para', 'con', 'en', 'por', 'a', 'al', 'sin'];

    /** El singular sugerido de un nombre en plural («Mis Estrellas» → «Mi Estrella», «Corazones» → «Corazón»). */
    public static function suggest(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $out = [];
        $stopped = false;
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            if (! $stopped && in_array(mb_strtolower($word), self::STOP, true)) {
                $stopped = true;
            }
            $out[] = $stopped ? $word : self::word($word);
        }

        return implode(' ', $out);
    }

    /** El singular del programa: el que guardó el negocio o, si no, el sugerido. */
    public static function singular(LoyaltyProgram $program): string
    {
        $own = trim((string) $program->currency_singular);

        return $own !== '' ? $own : self::suggest($program->currency_name);
    }

    /** El nombre que va con una cantidad: el singular con 1 (o −1) y el plural con cualquier otra. */
    public static function for(int $points, string $plural, string $singular): string
    {
        return abs($points) === 1 && $singular !== '' ? $singular : $plural;
    }

    /** Lo mismo con el programa. */
    public static function of(LoyaltyProgram $program, int $points): string
    {
        return self::for($points, $program->currency_name, self::singular($program));
    }

    private static function word(string $word): string
    {
        $lower = mb_strtolower($word);
        if (isset(self::WORDS[$lower])) {
            return self::like(self::WORDS[$lower], $word);
        }
        $n = mb_strlen($lower);
        if ($n < 3 || mb_substr($lower, -1) !== 's') {
            return $word;
        }
        $before = mb_substr($lower, -2, 1);
        // «-us», «-is» y «-ss» (Plus, Bonus, Gratis, Express) y las vocales con tilde (Más, Inglés) ya son singulares.
        if (in_array($before, ['u', 'i', 's', 'á', 'é', 'í', 'ó', 'ú'], true)) {
            return $word;
        }
        if ($before === 'a' || $before === 'o') {
            return mb_substr($word, 0, -1);
        }
        if ($before === 'e') {
            $upper = mb_strtoupper($word) === $word;
            if (preg_match('/ones$/u', $lower) === 1 && $n > 4) {
                return mb_substr($word, 0, -4).($upper ? 'ÓN' : 'ón');
            }
            $prev = mb_substr($lower, -3, 1);
            $prev2 = $n >= 4 ? mb_substr($lower, -4, 1) : '';
            $vowel = $prev2 !== '' && str_contains('aeiouáéíóú', $prev2);
            // «Felices» → «Feliz», pero «Dulces» → «Dulce».
            if ($prev === 'c' && $vowel) {
                return mb_substr($word, 0, -3).($upper ? 'Z' : 'z');
            }
            // Después de vocal, «-les», «-res», «-nes», «-des» y «-yes» pierden «es» (Flores, Tréboles, Dólares, Reyes);
            // «Detalles», «Verdes» o «Viajes» solo pierden la «s». Y «Rubíes» → «Rubí».
            if ((in_array($prev, ['l', 'r', 'n', 'd', 'y'], true) && $vowel && $n > 4) || $prev === 'í' || $prev === 'ú') {
                return mb_substr($word, 0, -2);
            }

            return mb_substr($word, 0, -1);
        }

        // Palabras en inglés terminadas en consonante y «s» (Coins, Points, Bucks).
        return mb_substr($word, 0, -1);
    }

    /** Una palabra que reemplaza a `$like` con sus mayúsculas (toda en mayúsculas o con la primera). */
    private static function like(string $text, string $like): string
    {
        if (mb_strlen($like) > 1 && mb_strtoupper($like) === $like) {
            return mb_strtoupper($text);
        }
        $first = mb_substr($like, 0, 1);

        return mb_strtoupper($first) === $first ? mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1) : $text;
    }
}
