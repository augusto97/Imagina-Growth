<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use Carbon\CarbonImmutable;

/**
 * Cuánto silencio es normal en una automatización (0.89.0, docs/diseno/se-mantiene-solo.md §3.2). Se mira cada cuánto entra gente en
 * los 60 días antes de la última entrada. Dejó de correr si lleva **más del doble del hueco más largo** que ya tuvo, y nunca antes de 3 días.
 *
 * Para que nada alarme sin motivo:
 *
 * - Hace falta conocerla: 8 personas o más en 5 días distintos. Una vez al mes, o un lote que entró de golpe, no es un ritmo.
 * - Con huecos disparejos, el doble se cumple por azar cada tanto. Ahí se exige además que un silencio así casi nunca pasaría (1 de cada
 *   50.000) con los días de la semana en que suele entrar gente: quien trabaja de lunes a viernes no se alarma un domingo.
 * - Los días cerrados del negocio (festivos y los de su agenda) no cuentan como silencio.
 */
final class FlowRhythm
{
    public const WINDOW_DAYS = 60;

    public const MIN_PEOPLE = 8;

    /** Días distintos con entradas. */
    public const MIN_DAYS = 5;

    public const MIN_SILENCE_HOURS = 72;

    /** Con menos huecos que estos, que se parezcan puede ser casualidad. */
    private const EVEN_GAPS = 8;

    /** Con qué probabilidad un silencio así pasaría por azar. */
    private const CHANCE = 0.00002;

    /** Cuánto pesa lo de todos los días frente a lo de cada día de la semana, que tiene pocos datos. */
    private const WEIGHT = 4;

    private const DAY = 86_400;

    /** @param  array<int, float>  $silent  por día de la semana (1 = lunes), qué tan normal es que no entre nadie (de 0 a 1) */
    private function __construct(
        public readonly int $last,
        /** El hueco más largo entre dos entradas, en horas. */
        public readonly float $longestHours,
        private readonly bool $even,
        private readonly array $silent,
        private readonly string $timezone,
    ) {}

    /**
     * @param  list<int>  $entries  cuándo entró cada quien (segundos, en orden), hasta 60 días antes de la última
     * @param  int  $people  cuántas personas distintas son
     * @param  int|null  $since  desde cuándo está activa, o la entrada anterior a esos 60 días: ese hueco también cuenta
     * @param  bool  $steady  false si que no entre nadie es normal en lo que la inicia (un grupo): nunca basta con el doble
     */
    public static function of(array $entries, int $people, ?int $since, string $timezone, bool $steady = true): ?self
    {
        if ($entries === [] || $people < self::MIN_PEOPLE) {
            return null;
        }
        $last = $entries[array_key_last($entries)];
        $start = max($last - self::WINDOW_DAYS * self::DAY, min($since ?? $entries[0], $entries[0]));
        $points = [$start, ...$entries];
        $longest = 0;
        $dates = [];
        foreach ($entries as $i => $at) {
            $longest = max($longest, $at - $points[$i]);
            $dates[self::date($at, $timezone)->toDateString()] = true;
        }
        if (count($dates) < self::MIN_DAYS) {
            return null;
        }

        return new self($last, $longest / 3600, $steady && self::even(array_keys($dates)), self::weekdays($dates, self::date($start, $timezone), self::date($last, $timezone)), $timezone);
    }

    /**
     * ¿Ya lleva demasiado sin nadie?
     *
     * @param  array<string, mixed>  $closed  días cerrados del negocio (`Y-m-d` en las claves)
     * @param  int|null  $open  desde cuándo podía entrar alguien, si es después de la última entrada (se volvió a encender)
     * @param  int  $minHours  nunca antes de estas horas
     */
    public function broke(int $now, array $closed = [], ?int $open = null, int $minHours = self::MIN_SILENCE_HOURS): bool
    {
        $from = max($this->last, $open ?? 0);
        $first = self::date($from, $this->timezone);
        $today = self::date($now, $this->timezone);
        $shut = count(array_filter(array_keys($closed), fn (string $day): bool => $day > $first->toDateString() && $day < $today->toDateString()));
        if (($now - $from) / 3600 - 24 * $shut <= max($minHours, 2 * $this->longestHours)) {
            return false;
        }
        if ($this->even) {
            return true;
        }
        $chance = 1.0;
        for ($day = $first->addDay(); $day->lt($today) && $chance > self::CHANCE; $day = $day->addDay()) {
            $chance *= isset($closed[$day->toDateString()]) ? 1 : $this->silent[$day->dayOfWeekIso];
        }

        return $chance <= self::CHANCE;
    }

    /**
     * Qué tan normal es que no entre nadie cada día de la semana. Con pocas semanas se apoya en lo de todos los días (y el último día
     * siempre tuvo gente: no cuenta como prueba).
     *
     * @param  array<string, true>  $dates
     * @return array<int, float>
     */
    private static function weekdays(array $dates, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $seen = array_fill(1, 7, 0);
        $with = $seen;
        for ($day = $from; $day->lt($to); $day = $day->addDay()) {
            $seen[$day->dayOfWeekIso]++;
            $with[$day->dayOfWeekIso] += isset($dates[$day->toDateString()]) ? 1 : 0;
        }
        $overall = (array_sum($seen) - array_sum($with) + 1) / (array_sum($seen) + 2);
        $out = [];
        foreach ($seen as $weekday => $n) {
            $out[$weekday] = ($n - $with[$weekday] + self::WEIGHT * $overall) / ($n + self::WEIGHT);
        }

        return $out;
    }

    /**
     * ¿Los huecos entre los días con gente se parecen? El más largo no pasa del doble del más corto.
     *
     * @param  non-empty-list<string>  $dates
     */
    private static function even(array $dates): bool
    {
        $gaps = [];
        for ($i = 1, $n = count($dates); $i < $n; $i++) {
            $gaps[] = (int) CarbonImmutable::parse($dates[$i - 1])->diffInDays(CarbonImmutable::parse($dates[$i]));
        }

        return count($gaps) >= self::EVEN_GAPS && max($gaps) <= 2 * min($gaps);
    }

    private static function date(int $at, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($at, $timezone)->startOfDay();
    }
}
