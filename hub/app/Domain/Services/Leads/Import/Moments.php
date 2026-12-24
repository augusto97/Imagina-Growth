<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Una fecha como la escribe cada programa (0.92.0): «2026-12-24 15:30», «24.12.2026 15:30:12», «12/24/2026 3:30 PM», «24 dic 2026»,
 * «Dec 24, 2026», «24 de dezembro de 2026», el número con el que Excel las guarda o el de un sistema (segundos desde 1970). Lo que no
 * trae zona es la hora del negocio, y lo que no trae hora queda a mediodía: así no cambia de día en ninguna zona.
 *
 * Si primero va el día o el mes lo decide todo el archivo (`DateOrder`); una fecha que solo se puede leer de una forma se lee así.
 */
final class Moments
{
    public const DAY_FIRST = 'dmy';

    public const MONTH_FIRST = 'mdy';

    public const NUMERIC = '/^(\d{1,2})[\/.\- ](\d{1,2})[\/.\- ](\d{4}|\d{2})(?:[ T,]+(\S.*))?$/u';

    private const ISO = '/^(\d{4})[\/.\-](\d{1,2})[\/.\-](\d{1,2})(?:[ T,]+(\S.*))?$/u';

    private const TIME = '/^(?:a las )?(\d{1,2})(?::(\d{2}))?(?::(\d{2}))?(?:[.,]\d+)?\s*(?:([ap])\.?\s?m\b\.?)?\s*(?:h|hrs?|horas)?\s*(z|(?:gmt|utc)?\s?[+\-]\d{1,2}(?::?\d{2})?|utc|gmt)?$/iu';

    private const MONTHS = ['ene' => 1, 'jan' => 1, 'feb' => 2, 'fev' => 2, 'mar' => 3, 'abr' => 4, 'apr' => 4, 'may' => 5, 'mai' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'aug' => 8,
        'sep' => 9, 'set' => 9, 'oct' => 10, 'out' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12, 'dez' => 12];

    /** @return array{at: CarbonImmutable, time: bool}|null en UTC, y si traía la hora */
    public static function parse(string $raw, string $order, string $timezone): ?array
    {
        $raw = trim($raw);
        if (preg_match('/\d/', $raw) !== 1 || mb_strlen($raw) > 60) {
            return null;
        }
        if (preg_match(self::ISO, $raw, $m) === 1) {
            return self::at((int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? '', $timezone);
        }
        if (preg_match(self::NUMERIC, $raw, $m) === 1) {
            [$day, $month] = $order === self::MONTH_FIRST ? [(int) $m[2], (int) $m[1]] : [(int) $m[1], (int) $m[2]];
            // «24/12» solo puede ser 24 de diciembre, diga lo que diga el resto.
            if ($month > 12 && $day <= 12) {
                [$day, $month] = [$month, $day];
            }

            return self::at(strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3], $month, $day, $m[4] ?? '', $timezone);
        }
        if (preg_match('/^\d+(?:[.,]\d+)?$/', $raw) === 1) {
            return self::number((float) str_replace(',', '.', $raw), $raw, $timezone);
        }

        return self::words($raw, $timezone);
    }

    /**
     * El número con el que Excel guarda una fecha, el de un sistema (segundos o milésimas) o «20261224».
     *
     * @return array{at: CarbonImmutable, time: bool}|null
     */
    private static function number(float $number, string $raw, string $timezone): ?array
    {
        if (preg_match('/^(20\d{2})(\d{2})(\d{2})$/', $raw, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return self::at((int) $m[1], (int) $m[2], (int) $m[3], '', $timezone);
        }
        if ($number >= 20_000 && $number < 80_000) {
            $day = CarbonImmutable::create(1899, 12, 30, 12)?->addDays((int) floor($number));
            $seconds = (int) round(($number - floor($number)) * 86400);

            return $day === null ? null : self::at($day->year, $day->month, $day->day, $seconds > 0 ? gmdate('H:i:s', $seconds) : '', $timezone);
        }
        $seconds = $number >= 1e12 ? $number / 1000 : $number;

        return $seconds >= 946_684_800 && $seconds < 2_000_000_000 ? ['at' => CarbonImmutable::createFromTimestampUTC((int) $seconds), 'time' => true] : null;
    }

    /**
     * «24 de diciembre de 2026, 3:30 p. m.», «Dec 24, 2026 3:30 PM», «jue, 24-dic-26».
     *
     * @return array{at: CarbonImmutable, time: bool}|null
     */
    private static function words(string $raw, string $timezone): ?array
    {
        $text = Words::key((string) preg_replace('/\b\d{1,2}:\d{2}.*$/u', '', $raw));
        $time = preg_match('/\b\d{1,2}:\d{2}.*$/u', $raw, $m) === 1 ? $m[0] : '';
        $month = null;
        $numbers = [];
        foreach (explode(' ', $text) as $word) {
            if (preg_match('/^(\d{1,4})(?:st|nd|rd|th|o|º)?$/u', $word, $n) === 1) {
                $numbers[] = $n[1];
            } elseif ($month === null && preg_match('/^\p{L}{3,10}$/u', $word) === 1) {
                $month = self::MONTHS[mb_substr($word, 0, 3)] ?? null;
            }
        }
        if ($month === null || count($numbers) !== 2) {
            return null;
        }
        [$day, $year] = strlen($numbers[0]) === 4 ? [$numbers[1], $numbers[0]] : $numbers;
        if (! in_array(strlen($year), [2, 4], true)) {
            return null;
        }

        return self::at(strlen($year) === 2 ? 2000 + (int) $year : (int) $year, $month, (int) $day, $time, $timezone);
    }

    /** @return array{at: CarbonImmutable, time: bool}|null */
    private static function at(int $year, int $month, int $day, string $time, string $timezone): ?array
    {
        if ($year < 1990 || $year > 2100 || ! checkdate($month, $day, $year)) {
            return null;
        }
        $hour = null;
        $zone = $timezone;
        if ($time !== '' && preg_match(self::TIME, trim(str_replace("\u{A0}", ' ', $time)), $m) === 1 && (($m[2] ?? '') !== '' || ($m[4] ?? '') !== '')) {
            $hour = (int) $m[1];
            $half = mb_strtolower($m[4] ?? '');
            $hour = $half === 'p' && $hour < 12 ? $hour + 12 : ($half === 'a' && $hour === 12 ? 0 : $hour);
            if (($m[5] ?? '') !== '') {
                $zone = preg_match('/([+\-])(\d{1,2}):?(\d{2})?/', $m[5], $offset) === 1 ? sprintf('%s%02d:%s', $offset[1], (int) $offset[2], $offset[3] ?? '00') : 'UTC';
            }
        }
        if ($hour !== null && ($hour > 23 || (int) ($m[2] ?? 0) > 59)) {
            $hour = null;
            $zone = $timezone;
        }
        try {
            $at = CarbonImmutable::create($year, $month, $day, $hour ?? 12, $hour === null ? 0 : (int) ($m[2] ?? 0), $hour === null ? 0 : min(59, (int) ($m[3] ?? 0)), $zone);
        } catch (Throwable) {
            return null;
        }

        return $at === null ? null : ['at' => $at->utc(), 'time' => $hour !== null];
    }
}
