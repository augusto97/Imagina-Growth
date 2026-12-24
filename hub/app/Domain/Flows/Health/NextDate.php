<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\SecondPurchaseDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * La próxima fecha de una automatización que empieza en un día de cada persona (0.89.0): «El próximo cumpleaños es el 3 de enero». Con las
 * mismas fechas que mira `DateTriggersCommand`. Que nadie entre en semanas ahí es normal; así se ve que no está dañada.
 */
final class NextDate
{
    /** @return array{next: string|null} el día (`Y-m-d`) en la hora del negocio, o null si nadie tiene esa fecha */
    public static function facts(Flow $flow, BusinessPulse $pulse): array
    {
        $trigger = (array) $flow->trigger;
        $today = $pulse->now->setTimezone($pulse->timezone())->startOfDay();
        $offset = (int) ($trigger['offset_days'] ?? 0);
        $people = fn () => DB::table('contacts')->where('workspace_id', $pulse->workspace->id)->whereNull('merged_into_id')->whereNull('deleted_at');
        // El día en que entra es la fecha de la persona más `$offset` (con días de anticipación, un número negativo).
        $day = fn (mixed $value): ?CarbonImmutable => is_string($value) ? CarbonImmutable::parse($value, 'UTC')->setTimezone($pulse->timezone())->startOfDay() : null;
        $plain = fn (mixed $value): ?CarbonImmutable => is_string($value) ? CarbonImmutable::parse($value, $pulse->timezone())->startOfDay() : null;

        $next = match ($trigger['attribute'] ?? null) {
            'birthday' => self::everyYear($people()->whereNotNull('birthday'), "DATE_FORMAT(birthday, '%m-%d')", $today),
            'first_order_anniversary' => self::everyYear($people()->where('first_order_at', '<', $today->utc()), "DATE_FORMAT(DATE_ADD(first_order_at, INTERVAL ? SECOND), '%m-%d')", $today, [$today->getOffset()]),
            'expected_next_order_at' => $day($people()->where('expected_next_order_at', '>=', $today->subDays($offset)->utc())->min('expected_next_order_at'))?->addDays($offset),
            'points_expiring_at' => $plain($people()->where('points_expiring', '>', 0)->where('points_expiring_at', '>=', $today->subDays($offset)->toDateString())->min('points_expiring_at'))?->addDays($offset),
            'renewal_at' => $plain($people()->where('renewal_at', '>=', $today->subDays($offset)->toDateString())->min('renewal_at'))?->addDays($offset),
            'second_purchase_due' => (function () use ($people, $today, $offset, $day, $pulse): ?CarbonImmutable {
                $wait = SecondPurchaseDays::for($pulse->workspace->id)['days'] - $offset;

                return $day($people()->where('orders_count', 1)->where('first_order_at', '>=', $today->subDays($wait)->utc())->min('first_order_at'))?->addDays($wait);
            })(),
            default => null,
        };

        return ['next' => $next?->toDateString()];
    }

    /**
     * El primero que toca: uno de lo que queda del año o, si no hay, el primero del año que viene. Lo del 29 de febrero se celebra el 28.
     *
     * @param  literal-string  $day  el mes y el día de cada persona
     * @param  list<int>  $with  los datos de `$day`
     */
    private static function everyYear(Builder $people, string $day, CarbonImmutable $today, array $with = []): ?CarbonImmutable
    {
        $row = (array) $people->selectRaw("MIN(CASE WHEN $day >= ? THEN $day END) AS coming, MIN($day) AS first", [...$with, $today->format('m-d'), ...$with, ...$with])->first();
        $found = $row['coming'] ?? $row['first'] ?? null;
        if (! is_string($found)) {
            return null;
        }
        $year = isset($row['coming']) ? $today->year : $today->year + 1;

        return $found === '02-29' && ! $today->setDate($year, 1, 1)->isLeapYear() ? $today->setDate($year, 2, 28) : $today->setDate($year, (int) substr($found, 0, 2), (int) substr($found, 3, 2));
    }
}
