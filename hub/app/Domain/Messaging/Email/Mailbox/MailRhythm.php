<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use Carbon\CarbonImmutable;

/**
 * Cada cuánto le llegan correos a una dirección, para saber si no recibir nada es raro **para ella** (0.96.0, docs/diseno/correo-que-entra.md §2).
 * Sale de sus últimas semanas: cuentan los días de la semana en que casi siempre le llega algo, sin los que el negocio cerró. Solo se dice de las
 * que reciben casi todos los días: en las demás, tres días sin nada no significan nada.
 */
final readonly class MailRhythm
{
    /** Las semanas de su historia que se miran. */
    public const WEEKS = 4;

    /** «Casi todos los días»: cuatro días de la semana por lo menos, y en esos días casi nunca falta. */
    private const WEEKDAYS = 4;

    private const SHARE = 0.75;

    /** Con menos días que estos todavía no se sabe qué es normal. */
    private const DAYS = 10;

    /** En días hábiles: dos como mínimo; y a la que recibe casi todos los días, una semana de trabajo sin nada siempre le es raro. */
    private const AT_LEAST = 2;

    private const AT_MOST = 5;

    private function __construct(public CarbonImmutable $since, public int $quiet, public int $normal, private int $working) {}

    /**
     * @param  array<string, true>  $got  los días en que le llegó algo, `Y-m-d`
     * @param  array<string, true>  $closed  los que el negocio no abrió
     * @param  CarbonImmutable  $from  el primer día del que hay historia, en la hora del negocio
     * @param  CarbonImmutable  $today  hoy no cuenta: no ha terminado
     * @return self|null null si no recibe casi todos los días o no le ha faltado ninguno completo
     */
    public static function of(array $got, array $closed, CarbonImmutable $from, CarbonImmutable $today): ?self
    {
        ksort($got);
        $last = array_key_last($got);
        if ($last === null) {
            return null;
        }
        $open = [];
        for ($day = $from->startOfDay(); $day->lt($today->startOfDay()); $day = $day->addDay()) {
            if (! isset($closed[$day->toDateString()])) {
                $open[$day->toDateString()] = $day;
            }
        }
        $past = array_filter($open, fn (string $date): bool => $date <= $last, ARRAY_FILTER_USE_KEY);
        $usual = self::usual($past, $got);
        if (count($usual) < self::WEEKDAYS) {
            return null;
        }
        $mine = fn (CarbonImmutable $day): bool => in_array($day->dayOfWeekIso, $usual, true);
        $total = $missed = $run = $longest = 0;
        foreach (array_filter($past, $mine) as $date => $day) {
            $total++;
            $run = isset($got[$date]) ? 0 : $run + 1;
            $missed += $run > 0 ? 1 : 0;
            $longest = max($longest, $run);
        }
        $with = $total - $missed;
        // Sin contar su vacío más largo: que haya fallado una semana no la vuelve una que recibe de vez en cuando.
        if ($with < self::DAYS || $with / ($total - $longest) < self::SHARE) {
            return null;
        }
        $silent = array_filter(array_diff_key($open, $past), $mine);
        if ($silent === []) {
            return null;
        }
        // Cuántos seguidos sin nada pasarían por casualidad menos de una vez en cien, y siempre más que los que ya pasaron.
        $normal = max(self::AT_LEAST, $longest + 1, (int) ceil(log(0.01) / log(($missed + 1) / ($total + 2))));

        return new self(reset($silent), count($silent), min(self::AT_MOST, $normal), count(array_filter($silent, fn (CarbonImmutable $d): bool => ! $d->isWeekend())));
    }

    /** ¿Ya es raro para ella? */
    public function odd(): bool
    {
        return $this->quiet >= $this->normal && $this->working >= self::AT_LEAST;
    }

    /**
     * Los días de la semana (1, lunes) en que casi siempre le llega algo.
     *
     * @param  array<string, CarbonImmutable>  $days
     * @param  array<string, true>  $got
     * @return list<int>
     */
    private static function usual(array $days, array $got): array
    {
        $seen = $with = array_fill(1, 7, 0);
        foreach ($days as $date => $day) {
            $seen[$day->dayOfWeekIso]++;
            $with[$day->dayOfWeekIso] += isset($got[$date]) ? 1 : 0;
        }

        return array_values(array_filter(range(1, 7), fn (int $w): bool => $seen[$w] >= 2 && $seen[$w] < $with[$w] * 2));
    }
}
