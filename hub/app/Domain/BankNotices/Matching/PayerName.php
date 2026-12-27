<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Matching;

use Illuminate\Support\Str;

/**
 * ¿El nombre que da el banco es el de esta persona? (0.96.0). Los bancos lo escriben a su manera: los apellidos primero, sin tildes, con iniciales
 * o cortado («GOMEZ RUIZ ANA M»).
 */
final class PayerName
{
    /** Dos palabras enteras iguales y nada que lo contradiga. */
    public const SAME = 'same';

    /** Se parece: una palabra y una inicial, o dos palabras con otro apellido de más. */
    public const LIKELY = 'likely';

    /** No se puede saber: uno de los dos no lo dice, o solo se conoce el nombre de pila. */
    public const UNKNOWN = 'unknown';

    public const OTHER = 'other';

    private const IGNORED = ['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e', 'da', 'do', 'dos', 'san', 'sr', 'sra', 'don', 'dona', 'dr', 'dra', 'sas', 'sa', 'ltda', 'cia', 'cv', 'srl', 'ca'];

    /** @return self::SAME|self::LIKELY|self::UNKNOWN|self::OTHER */
    public static function compare(?string $payer, ?string $person): string
    {
        [$a, $b] = [self::words($payer), self::words($person)];
        if ($a === [] || $b === []) {
            return self::UNKNOWN;
        }
        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];
        $full = 0;
        $part = 0;
        // Primero las iguales, para que «Ana» no gaste la «A.» de otra.
        foreach ($short as $i => $word) {
            $at = strlen($word) > 1 ? array_search($word, $long, true) : false;
            if ($at !== false) {
                unset($short[$i], $long[$at]);
                $full++;
            }
        }
        foreach ($short as $i => $word) {
            foreach ($long as $at => $other) {
                if (str_starts_with($other, $word) || str_starts_with($word, $other)) {
                    unset($short[$i], $long[$at]);
                    $part++;

                    break;
                }
            }
        }

        return match (true) {
            $full >= 2 && $short === [] => self::SAME,
            $full >= 2, $full === 1 && $part >= 1 && $short === [] => self::LIKELY,
            // «Ana» o «Tatis 🌸» en el celular no dice que no sea ella.
            count($a) === 1 || count($b) === 1 => self::UNKNOWN,
            default => self::OTHER,
        };
    }

    /** @return list<string> */
    private static function words(?string $name): array
    {
        $words = preg_split('/[^a-z0-9ñ]+/', strtolower(Str::ascii((string) $name))) ?: [];

        return array_values(array_filter($words, fn (string $w): bool => $w !== '' && ! in_array($w, self::IGNORED, true)));
    }
}
