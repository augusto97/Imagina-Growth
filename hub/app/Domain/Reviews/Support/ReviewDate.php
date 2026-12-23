<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * La fecha de una reseña en un archivo (0.84.0, S35), como la escribe cada quien: `31/12/2025` (el Excel de la región),
 * `2025-12-31` con o sin hora, `5 de noviembre de 2025`, `05-nov-2025` o `Nov 5, 2025`. Con números, primero va el día, salvo
 * que el mismo archivo demuestre que va el mes (`monthFirst`). Lo que no se entiende no se adivina.
 */
final class ReviewDate
{
    /** Los meses por sus tres primeras letras, en español y en inglés. */
    private const MONTHS = [
        'ene' => 1, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'aug' => 8,
        'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12,
    ];

    private const TIME = '/[ T,]+(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?\s*(a\.?\s?m\.?|p\.?\s?m\.?)?\s*(Z|UTC|GMT|[+-]\d{2}:?\d{2})?$/iu';

    /** @param  iterable<string>  $values */
    public static function monthFirst(iterable $values): bool
    {
        $month = false;
        foreach ($values as $value) {
            if (preg_match('/^\s*(\d{1,2})[-\/.](\d{1,2})[-\/.]\d{2,4}\b/', $value, $m) !== 1) {
                continue;
            }
            if ((int) $m[1] > 12) {
                return false;
            }
            $month = $month || (int) $m[2] > 12;
        }

        return $month;
    }

    /**
     * @return array{at: CarbonImmutable, day: string}|null el momento (al mediodía si no trae hora) y el día como está escrito, para la huella
     */
    public static function parse(string $value, string $timezone, bool $monthFirst = false): ?array
    {
        $value = trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $value));
        [$hour, $minute, $second, $zone] = [12, 0, 0, null];
        if (preg_match(self::TIME, $value, $m) === 1) {
            $half = Str::lower(substr($m[4] ?? '', 0, 1));
            $hour = $half === '' ? (int) $m[1] : (int) $m[1] % 12 + ($half === 'p' ? 12 : 0);
            [$minute, $second, $zone] = [(int) $m[2], (int) ($m[3] ?? 0), ($m[5] ?? '') !== '' ? $m[5] : null];
            $value = substr($value, 0, -strlen($m[0]));
        }
        $day = self::day($value, $monthFirst);
        if ($day === null || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        try {
            $at = CarbonImmutable::create($day[0], $day[1], $day[2], $hour, $minute, $second, match (true) {
                $zone === null => $timezone, in_array(strtoupper($zone), ['Z', 'UTC', 'GMT'], true) => 'UTC', default => $zone,
            })?->utc();
        } catch (Throwable) {
            return null;
        }

        return $at === null ? null : ['at' => $at, 'day' => $zone === null ? sprintf('%04d-%02d-%02d', ...$day) : $at->toDateString()];
    }

    /** @return array{0: int, 1: int, 2: int}|null año, mes y día, si existe */
    private static function day(string $value, bool $monthFirst): ?array
    {
        $value = Str::lower(Str::ascii(trim($value, ' ,')));
        $value = (string) preg_replace('/^[a-z]+,? (?=\d{1,2}(?: de |[ \-\/.]+)[a-z])/', '', $value);   // «viernes, 5 de noviembre…»
        $date = match (true) {
            preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $m) === 1 => [(int) $m[1], (int) $m[2], (int) $m[3]],
            preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4}|\d{2})$/', $value, $m) === 1 => [self::year($m[3]), (int) $m[$monthFirst ? 1 : 2], (int) $m[$monthFirst ? 2 : 1]],
            preg_match('/^(\d{1,2})(?: de |[ \-\/.]+)([a-z]{3,})\.?(?: del? |[ \-\/.,]+)(\d{4}|\d{2})$/', $value, $m) === 1 => [self::year($m[3]), self::month($m[2]), (int) $m[1]],
            preg_match('/^([a-z]{3,})\.? (\d{1,2})(?:st|nd|rd|th)?,? (\d{4})$/', $value, $m) === 1 => [(int) $m[3], self::month($m[1]), (int) $m[2]],
            default => null,
        };

        return $date !== null && $date[0] >= 1990 && checkdate($date[1], $date[2], $date[0]) ? $date : null;
    }

    private static function year(string $value): int
    {
        return strlen($value) === 2 ? 2000 + (int) $value : (int) $value;
    }

    private static function month(string $name): int
    {
        return self::MONTHS[substr($name, 0, 3)] ?? 0;
    }
}
