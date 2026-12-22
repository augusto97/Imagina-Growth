<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\AskData;

use Carbon\CarbonImmutable;

/**
 * Las fechas de hoy para una consulta fijada (0.78.0). La consulta se guarda con las fechas del día en que se preguntó:
 * «¿cuánto vendí este mes?» fijada en diciembre seguía mostrando diciembre en enero. Se deduce de esas fechas y de la
 * pregunta (así también sirve para las que ya estaban fijadas): lo que llegaba hasta ese día (o hasta ayer) se corre a hoy,
 * y «el mes pasado», al mes pasado de hoy. Lo que habla de fechas concretas («en diciembre», «del 1 al 15») no se mueve.
 */
final class SavedPeriod
{
    /** «del 1 al 15», «en diciembre», «2025», «24/12». */
    private const FIXED = '/\b(enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre|20\d\d|del?\s+\d{1,2}\s+al?\s+\d{1,2})\b|\d{1,2}\/\d{1,2}/u';

    private const DAYS = '/\b\d+\s*d[ií]as\b/u';

    /** Cómo se dice cada periodo en la pregunta. */
    private const WORDS = ['month' => '/\bmes(?:es)?\b/u', 'year' => '/\baño\b/u', 'week' => '/\bsemanas?\b/u', 'quarter' => '/\btrimestre\b/u'];

    /** @return array{0: string, 1: string} desde y hasta, AAAA-MM-DD */
    public static function dates(string $from, string $to, string $question, CarbonImmutable $asked, CarbonImmutable $today): array
    {
        $question = mb_strtolower($question);
        $asked = $asked->startOfDay();
        $today = $today->startOfDay();
        $a = CarbonImmutable::createFromFormat('!Y-m-d', $from, $today->getTimezone());
        $b = CarbonImmutable::createFromFormat('!Y-m-d', $to, $today->getTimezone());
        if ($a === null || $b === null || preg_match(self::FIXED, $question) === 1) {
            return [$from, $to];
        }
        $byDays = preg_match(self::DAYS, $question) === 1;
        if (! $byDays) {
            // «El mes pasado»: el periodo completo de antes.
            foreach (array_keys(self::WORDS) as $unit) {
                $last = self::back($asked, $unit);
                if ($a->isSameDay($last->startOf($unit)) && $b->isSameDay($last->endOf($unit))) {
                    $now = self::back($today, $unit);

                    return [$now->startOf($unit)->toDateString(), $now->endOf($unit)->toDateString()];
                }
            }
        }
        // Hasta ese día, o hasta el anterior («los últimos 7 días, sin hoy»).
        $offset = (int) round($b->diffInDays($asked, false));
        if ($offset < 0 || $offset > 1 || $a->gt($b)) {
            return [$from, $to];
        }
        $end = $today->subDays($offset);
        if (! $byDays) {
            foreach (self::WORDS as $unit => $word) {
                // «Este mes», aunque no lo diga: del día 1 a hoy es el mes. La semana y el trimestre, solo si los nombra.
                $named = preg_match($word, $question) === 1;
                if ($a->isSameDay($b->startOf($unit)) && ($named || (! $a->isSameDay($b) && in_array($unit, ['month', 'year'], true)))) {
                    return [$end->startOf($unit)->toDateString(), $end->toDateString()];
                }
            }
        }

        return [$end->subDays((int) round($a->diffInDays($b)))->toDateString(), $end->toDateString()];
    }

    private static function back(CarbonImmutable $day, string $unit): CarbonImmutable
    {
        return $day->startOf($unit)->subDay();
    }
}
