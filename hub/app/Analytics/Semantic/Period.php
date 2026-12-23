<?php

declare(strict_types=1);

namespace App\Analytics\Semantic;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Rango de fechas en la zona horaria del espacio de trabajo, con su
 * comparación y granularidad. Las fronteras en UTC son [fromUtc, toUtc).
 */
final class Period
{
    /** Hasta cuántos días tiene sentido «los mismos días del mes pasado»: un periodo más largo se compara con el anterior. */
    private const MONTH_MAX_DAYS = 31;

    public function __construct(
        public readonly CarbonImmutable $from,   // inicio del primer día (zona del espacio de trabajo)
        public readonly CarbonImmutable $to,     // inicio del día siguiente al último
        public readonly string $timezone,
        public readonly string $granularity,     // day | week | month
        public readonly ?Period $compare = null,
        public readonly string $compareMode = 'previous',
        public readonly ?CarbonImmutable $historyFrom = null,   // desde cuándo hay datos, si por eso no se compara (`since`)
    ) {}

    /**
     * `$compare`: previous | year | month | none. Sin decirlo (0.76.0), un mes del calendario (este mes o uno cerrado) se
     * compara con los mismos días del mes pasado y lo demás con el periodo anterior: la misma regla en el Inicio,
     * Resultados, la API y las preguntas a los datos.
     *
     * Un periodo que llega hasta hoy se compara siempre hasta la misma hora (0.84.0): «7 días» a las 9:40 a. m. contra los
     * 7 días anteriores hasta las 9:00. Contra el día completo, toda la mañana salía «peor» que antes.
     */
    public static function make(string $timezone, ?string $from, ?string $to, ?string $compare = null, ?string $granularity = null): self
    {
        $tz = in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
        $end = $to !== null && $to !== '' ? CarbonImmutable::parse($to, $tz)->startOfDay()->addDay() : CarbonImmutable::now($tz)->startOfDay()->addDay();
        $start = $from !== null && $from !== '' ? CarbonImmutable::parse($from, $tz)->startOfDay() : $end->subDays(30);
        if ($start >= $end) {
            throw new InvalidArgumentException('El rango de fechas no es válido.');
        }
        if ($start->diffInDays($end) > 800) {
            $start = $end->subDays(800);
        }
        $days = (int) round($start->diffInDays($end));
        $gran = in_array($granularity, ['day', 'week', 'month'], true) ? $granularity : ($days <= 62 ? 'day' : ($days <= 190 ? 'week' : 'month'));

        $monthEnd = $start->addMonth();
        $compare ??= $start->day === 1 && $end <= $monthEnd && ($end->equalTo($monthEnd) || CarbonImmutable::now($tz) < $end) ? 'month' : 'previous';
        if ($compare === 'month' && $days > self::MONTH_MAX_DAYS) {
            $compare = 'previous';
        }
        $cmp = match ($compare) {
            'previous' => new self(...[...self::toTheHour($start->subDays($days), $start, $start, $end), $tz, $gran]),
            'year' => new self(...[...self::toTheHour($start->subYear(), $end->subYear(), $start, $end), $tz, $gran]),
            'month' => new self(...[...self::sameDaysLastMonth($start, $end), $tz, $gran]),
            default => null,
        };

        return new self($start, $end, $tz, $gran, $cmp, $compare);
    }

    /**
     * El mismo periodo, sin comparación si el negocio todavía no tenía historia al empezar el tramo anterior (0.84.0). La
     * pantalla dice desde cuándo hay datos (`history_from`) en lugar de un porcentaje que no significa nada.
     */
    public function since(?CarbonImmutable $history): self
    {
        if ($this->compare === null || HistoryStart::covers($history, $this->compare->from, $this->compare->to)) {
            return $this;
        }

        return new self($this->from, $this->to, $this->timezone, $this->granularity, null, $this->compareMode, $history);
    }

    /**
     * El tramo con el que se compara, cortado en la hora cerrada que va si el periodo (`$start` a `$end`) todavía corre.
     * Al menos una hora: nunca un tramo vacío.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function toTheHour(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $now = CarbonImmutable::now($start->getTimezone());

        return $now >= $start && $now < $end ? [$from, $from->addHours(max(1, (int) floor($start->diffInHours($now))))->min($to)] : [$from, $to];
    }

    /**
     * Los mismos días del mes anterior, sin pisar el periodo (el 31 de marzo se compara con todo febrero). Si el periodo
     * todavía corre, se corta en la hora cerrada que va (0.76.0): el 10 de diciembre a las 14:37, hasta el 10 de noviembre a
     * las 14:00. Un mes completo se compara con el mes anterior completo, aunque tenga más días. `from` incluido y `to`
     * excluido. Es el tramo de `MoneyGenerated::sameStretchLastMonth`.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function sameDaysLastMonth(CarbonImmutable $start, CarbonImmutable $end, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now($start->getTimezone());
        $from = $start->subMonthNoOverflow();
        $to = match (true) {
            $now >= $start && $now < $end => $from->addHours(max(1, (int) floor($start->diffInHours($now)))),
            $start->day === 1 && $end->equalTo($start->addMonth()) => $start,
            default => $from->addDays((int) round($start->diffInDays($end))),
        };

        return [$from, $to->min($start)];
    }

    public function fromUtc(): string
    {
        return $this->from->utc()->format('Y-m-d H:i:s');
    }

    public function toUtc(): string
    {
        return $this->to->utc()->format('Y-m-d H:i:s');
    }

    public function days(): int
    {
        return (int) round($this->from->diffInDays($this->to));
    }

    /** Desfase de la zona en segundos (LATAM no usa horario de verano; se toma al inicio del rango). */
    public function offsetSeconds(): int
    {
        return $this->from->getOffset();
    }

    /**
     * Claves de los periodos (Y-m-d del inicio) para rellenar series. Las semanas empiezan el lunes, como
     * `toMonday` en ClickHouse: Carbon toma el primer día del idioma (domingo en es_CO, es_MX y es_VE).
     *
     * @return list<string>
     */
    public function buckets(): array
    {
        $out = [];
        $cursor = match ($this->granularity) {
            'week' => $this->from->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $this->from->startOfMonth(),
            default => $this->from,
        };
        while ($cursor < $this->to) {
            $out[] = $cursor->toDateString();
            $cursor = match ($this->granularity) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonth(),
                default => $cursor->addDay(),
            };
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->subDay()->toDateString(),
            'timezone' => $this->timezone,
            'granularity' => $this->granularity,
            'compare' => $this->compare === null ? null : [
                'mode' => $this->compareMode,
                'from' => $this->compare->from->toDateString(),
                // El tramo puede cortar a mitad de un día (hasta la misma hora): ese día también cuenta.
                'to' => $this->compare->to->subSecond()->toDateString(),
            ],
            'history_from' => $this->historyFrom?->toDateString(),
        ];
    }
}
