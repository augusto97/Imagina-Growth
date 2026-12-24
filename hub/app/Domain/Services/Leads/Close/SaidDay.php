<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * El día que hay en unas palabras del chat (0.92.0, docs/diseno/venta-en-el-chat.md §6): «mañana» dicho ayer es hoy. Lo saca el código y no la IA, contando
 * desde el día en que se dijo. Lo que no dice un día exacto guarda qué tan ancho es (`span`: la semana, el mes o su final), para no inventar uno;
 * lo que se puede entender de dos maneras, o de ninguna, es null.
 */
final class SaidDay
{
    private const WEEKDAYS = ['lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6, 'domingo' => 7];

    private const MONTHS = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];

    private const NUMBERS = ['un' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'diez' => 10, 'quince' => 15, 'veinte' => 20];

    /**
     * @param  CarbonImmutable  $said  cuándo se dijo, en la zona del negocio
     * @return array{day: string, hour: string|null, span: 'day'|'week'|'month'|'month_end'}|null
     */
    public static function read(string $words, CarbonImmutable $said): ?array
    {
        $text = ' '.trim((string) preg_replace('/[^a-z0-9:\/]+/', ' ', strtolower(Str::ascii($words)))).' ';
        $text = (string) preg_replace('/ a ?m /', ' am ', (string) preg_replace('/ p ?m /', ' pm ', $text));
        $hour = self::hour($text);
        // «En la mañana» es la hora, no el día siguiente.
        $text = (string) preg_replace('/ (?:en|por|de|a) la manana(?= )/', ' ', $text);
        $today = $said->startOfDay();
        $day = fn (CarbonImmutable $d): array => ['day' => $d->toDateString(), 'hour' => $hour, 'span' => 'day'];

        if (str_contains($text, ' pasado manana ')) {
            return $day($today->addDays(2));
        }
        if (str_contains($text, ' manana ')) {
            return $day($today->addDay());
        }
        if (preg_match('/ (?:hoy|esta tarde|esta noche|esta manana|ahorita|mas tarde) /', $text) === 1) {
            return $day($today);
        }
        if (preg_match_all('/ ('.implode('|', array_keys(self::WEEKDAYS)).')(?= )/', $text, $m) > 0) {
            if (count(array_unique($m[1])) !== 1 || preg_match('/ otr[oa] /', $text) === 1) {
                return null;
            }
            $target = self::WEEKDAYS[$m[1][0]];

            return $day($today->addDays((($target - $today->dayOfWeekIso + 6) % 7) + 1));
        }
        if (preg_match('/ (\d{1,2}) de ('.implode('|', array_keys(self::MONTHS)).') /', $text, $m) === 1) {
            return ($d = self::onMonth((int) $m[1], self::MONTHS[$m[2]], $today)) !== null ? $day($d) : null;
        }
        if (preg_match('/ (\d{1,2})\/(\d{1,2})(?:\/\d{2,4})? /', $text, $m) === 1) {
            return ($d = self::onMonth((int) $m[1], (int) $m[2], $today)) !== null ? $day($d) : null;
        }
        if (preg_match('/ (?:el|dia) (\d{1,2}) /', $text, $m) === 1) {
            return ($d = self::onDay((int) $m[1], $today)) !== null ? $day($d) : null;
        }
        $n = '(\d{1,2}|'.implode('|', array_keys(self::NUMBERS)).')';
        if (preg_match('/ en '.$n.' dias? /', $text, $m) === 1) {
            $days = self::number($m[1]);

            return $day($today->addDays(match ($days) {
                8 => 7, 15 => 14, default => $days
            })); // «en ocho días» es el mismo día de la otra semana
        }
        if (preg_match('/ en '.$n.' semanas? /', $text, $m) === 1) {
            return ['day' => $today->startOfWeek(CarbonImmutable::MONDAY)->addWeeks(self::number($m[1]))->toDateString(), 'hour' => null, 'span' => 'week'];
        }
        if (preg_match('/ (?:la )?(?:(?:proxima|otra|siguiente) semana|semana (?:que viene|entrante|siguiente|proxima)) /', $text) === 1) {
            return ['day' => $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek()->toDateString(), 'hour' => null, 'span' => 'week'];
        }
        if (preg_match('/ (?:a |al )?(?:fin|final|finales) de(?:l| este)? mes /', $text) === 1) {
            return ['day' => $today->endOfMonth()->toDateString(), 'hour' => null, 'span' => 'month_end'];
        }
        if (preg_match('/ (?:el )?(?:(?:proximo|otro|siguiente) mes|mes (?:que viene|entrante|siguiente|proximo)) /', $text) === 1) {
            return ['day' => $today->startOfMonth()->addMonth()->toDateString(), 'hour' => null, 'span' => 'month'];
        }
        if (preg_match('/ (?:en|para) ('.implode('|', array_keys(self::MONTHS)).') /', $text, $m) === 1) {
            $first = $today->startOfMonth()->setMonth(self::MONTHS[$m[1]]);

            return ['day' => ($first->lt($today->startOfMonth()) ? $first->addYear() : $first)->toDateString(), 'hour' => null, 'span' => 'month'];
        }

        return $hour !== null ? $day($today) : null; // solo la hora: es hoy
    }

    /** «A las 3» de la tarde, «9:30 am», «8 de la noche». Sin decir mañana o tarde, de 1 a 6 es la tarde. */
    private static function hour(string $text): ?string
    {
        if (preg_match('/ (?:a las?|tipo|sobre las) (\d{1,2})(?::(\d{2}))?(?: (am|pm))?(?= )/', $text, $m) !== 1 && preg_match('/ (\d{1,2})(?::(\d{2}))? (am|pm)(?= )/', $text, $m) !== 1) {
            return null;
        }
        $h = (int) $m[1];
        $half = $m[3] ?? '';
        $late = $half === 'pm' || preg_match('/ de la (?:tarde|noche) /', $text) === 1;
        $early = $half === 'am' || preg_match('/ de la manana /', $text) === 1;
        if ($h > 23 || (int) ($m[2] ?? 0) > 59 || (($late || $early) && $h > 12)) {
            return null;
        }
        $h = match (true) {
            $late => $h % 12 + 12,
            $early => $h % 12,
            $h >= 1 && $h <= 6 => $h + 12,
            default => $h,
        };

        return sprintf('%02d:%02d', $h, (int) ($m[2] ?? 0));
    }

    private static function number(string $word): int
    {
        return is_numeric($word) ? (int) $word : (self::NUMBERS[$word] ?? 0);
    }

    /** Ese día de ese mes: el de este año o, si ya pasó, el del otro. */
    private static function onMonth(int $day, int $month, CarbonImmutable $today): ?CarbonImmutable
    {
        foreach ([$today->year, $today->year + 1] as $year) {
            if (checkdate($month, $day, $year)) {
                $date = $today->setDate($year, $month, $day);
                if ($date->gte($today)) {
                    return $date;
                }
            }
        }

        return null;
    }

    /** «El 15»: el próximo 15. */
    private static function onDay(int $day, CarbonImmutable $today): ?CarbonImmutable
    {
        for ($i = 0; $i < 3 && $day >= 1; $i++) {
            $month = $today->startOfMonth()->addMonths($i);
            if ($day <= $month->daysInMonth && $month->setDay($day)->gte($today)) {
                return $month->setDay($day);
            }
        }

        return null;
    }
}
