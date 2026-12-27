<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * La fecha y la hora que dice un aviso (0.96.0): «24/12/2026 15:42», «2026-12-24 3:42 p. m.», «24 de diciembre de 2026», «24-dic-26».
 */
final class NoticeTime
{
    private const MONTHS = ['ene' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12];

    /** Un banco avisa el mismo día o el siguiente hábil. Más lejos, algo se leyó mal. */
    private const FAR_DAYS = 7;

    /**
     * @param  CarbonImmutable  $sent  cuándo lo mandó el banco: si la fecha no se entiende o no cuadra, vale esta
     */
    public static function read(?string $said, string $timezone, CarbonImmutable $sent): CarbonImmutable
    {
        $text = strtolower(Str::ascii((string) $said));
        $best = null;
        foreach (self::dates($text) as [$year, $month, $day]) {
            if (! checkdate($month, $day, $year)) {
                continue;
            }
            [$hour, $minute] = self::hour($text) ?? [null, null];
            $at = CarbonImmutable::create($year, $month, $day, $hour ?? 12, $minute ?? 0, 0, $timezone);
            if ($at === null) {
                continue;
            }
            // Sin hora, la del correo si es del mismo día.
            $at = $hour === null && $at->isSameDay($sent->setTimezone($timezone)) ? $sent : $at;
            if (abs($at->diffInDays($sent, false)) <= self::FAR_DAYS && ($best === null || abs($at->diffInSeconds($sent, false)) < abs($best->diffInSeconds($sent, false)))) {
                $best = $at;
            }
        }

        return ($best ?? $sent)->utc();
    }

    /**
     * El día va primero; el mes, solo si el día no puede ser o queda más lejos (algunos sistemas escriben 12/24).
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function dates(string $text): array
    {
        if (preg_match('/\b(\d{4})[\/.-](\d{1,2})[\/.-](\d{1,2})\b/', $text, $m) === 1) {
            return [[(int) $m[1], (int) $m[2], (int) $m[3]]];
        }
        $year = fn (string $y): int => strlen($y) === 2 ? 2000 + (int) $y : (int) $y;
        if (preg_match('/\b(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4}|\d{2})\b/', $text, $m) === 1) {
            return [[$year($m[3]), (int) $m[2], (int) $m[1]], [$year($m[3]), (int) $m[1], (int) $m[2]]];
        }
        $months = implode('|', array_keys(self::MONTHS));
        if (preg_match('/\b(\d{1,2})(?:\s+de|\s*[\/.-])?\s*('.$months.')[a-z]*\.?(?:\s+del?|\s*[\/.,-])?\s*(\d{4}|\d{2})\b/', $text, $m) === 1) {
            return [[$year($m[3]), self::MONTHS[$m[2]], (int) $m[1]]];
        }

        return preg_match('/\b('.$months.')[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})\b/', $text, $m) === 1 ? [[(int) $m[3], self::MONTHS[$m[1]], (int) $m[2]]] : [];
    }

    /** @return array{0: int, 1: int}|null */
    private static function hour(string $text): ?array
    {
        if (preg_match('/\b(\d{1,2}):(\d{2})(?::\d{2})?(?:\.\d+)?\s*([ap])?/', $text, $m) !== 1 || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        $hour = (int) $m[1];
        $half = $m[3] ?? '';

        return [match (true) {
            $half === 'p' && $hour < 12 => $hour + 12,
            $half === 'a' && $hour === 12 => 0,
            default => $hour,
        }, (int) $m[2]];
    }
}
