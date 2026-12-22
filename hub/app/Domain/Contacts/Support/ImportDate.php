<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

/**
 * Las fechas de un archivo de contactos (0.78.0). Aquí se escribe día/mes/año, y `strtotime` leía «05/03/1990» como mayo y
 * perdía «25/03/1990». El orden se decide con toda la columna: solo si alguna fecha no cabe como día/mes (03/25/1990) y
 * ninguna lo contradice, el archivo está en mes/día. También acepta AAAA-MM-DD y «5 de marzo de 1990».
 */
final class ImportDate
{
    public const DAY_FIRST = 'dmy';

    public const MONTH_FIRST = 'mdy';

    private const NUMERIC = '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4}|\d{2})(?:[ T,].*)?$/u';

    private const ISO = '/^(\d{4})[\/.\-](\d{1,2})[\/.\-](\d{1,2})(?:[ T,].*)?$/u';

    private const MONTHS = ['ene' => 1, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'aug' => 8,
        'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12];

    /** @param  iterable<string>  $values  toda la columna */
    public static function order(iterable $values): string
    {
        $monthFirst = false;
        foreach ($values as $value) {
            if (preg_match(self::NUMERIC, trim($value), $m) !== 1) {
                continue;
            }
            if ((int) $m[1] > 12) {
                return self::DAY_FIRST;
            }
            $monthFirst = $monthFirst || (int) $m[2] > 12;
        }

        return $monthFirst ? self::MONTH_FIRST : self::DAY_FIRST;
    }

    /** `Y-m-d`, o null si no se entiende. `$past`: un cumpleaños no puede ser futuro («05/03/90» es de 1990). */
    public static function parse(string $raw, string $order = self::DAY_FIRST, bool $past = false): ?string
    {
        $raw = trim($raw);
        if (preg_match(self::ISO, $raw, $m) === 1) {
            return self::date((int) $m[1], (int) $m[2], (int) $m[3], $past);
        }
        if (preg_match(self::NUMERIC, $raw, $m) === 1) {
            [$day, $month] = $order === self::MONTH_FIRST ? [(int) $m[2], (int) $m[1]] : [(int) $m[1], (int) $m[2]];

            return self::date(self::year($m[3], $past), $month, $day, $past);
        }
        // «5 de marzo de 1990», «5-mar-90» y «March 5, 1990».
        $words = preg_split('/[^\p{L}\d]+/u', mb_strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_filter($words, fn (string $w) => ! in_array($w, ['de', 'del', 'of'], true)));
        if (count($words) !== 3) {
            return null;
        }
        [$day, $name, $year] = ctype_digit($words[0]) ? $words : [$words[1], $words[0], $words[2]];
        $month = self::MONTHS[mb_substr($name, 0, 3)] ?? null;
        if ($month === null || preg_match('/^\d{1,2}$/', $day) !== 1 || preg_match('/^(\d{2}|\d{4})$/', $year) !== 1) {
            return null;
        }

        return self::date(self::year($year, $past), $month, (int) $day, $past);
    }

    private static function year(string $year, bool $past): int
    {
        if (strlen($year) === 4) {
            return (int) $year;
        }

        return 2000 + (int) $year - ($past && (int) $year > (int) date('y') ? 100 : 0);
    }

    private static function date(int $year, int $month, int $day, bool $past): ?string
    {
        if ($year < 1900 || $year > 2100 || ! checkdate($month, $day, $year)) {
            return null;
        }
        $date = sprintf('%04d-%02d-%02d', $year, $month, $day);

        return $past && $date > date('Y-m-d') ? null : $date;
    }
}
