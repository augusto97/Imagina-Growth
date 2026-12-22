<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Models\BillingSubscription;
use Carbon\CarbonImmutable;

/**
 * Qué parte del plan ya cobra una suscripción en un mes (0.74.0), para que la factura del mes no lo cobre otra vez:
 * cuántos negocios y clientes adicionales, y desde qué día queda sin cubrir si se canceló a mitad del mes.
 */
final readonly class SubscriptionCoverage
{
    private function __construct(public int $businesses, public int $extras, public ?CarbonImmutable $uncoveredFrom) {}

    /** @param string $period Y-m */
    public static function for(string $accountId, string $period): ?self
    {
        $start = CarbonImmutable::parse($period.'-01 00:00:00', 'UTC');
        $end = $start->addMonthNoOverflow();
        $live = BillingSubscription::liveFor($accountId);
        if ($live !== null && ($live->start_at === null || $live->start_at->lessThan($end))) {
            return new self($live->businesses, $live->extras, null);
        }
        $ended = BillingSubscription::query()->where('account_id', $accountId)->where('status', BillingSubscription::CANCELLED)
            ->where('ends_at', '>', $start)->orderByDesc('ends_at')->first();
        // La que termina el día 1 no cubre nada de este mes: va la factura normal.
        if ($ended === null || $ended->ends_at === null || $ended->ends_at->format('Y-m-d') === $start->format('Y-m-d')) {
            return null;
        }

        return new self($ended->businesses, $ended->extras, $ended->ends_at->lessThan($end) ? $ended->ends_at->toImmutable() : null);
    }

    /** La parte del mes que queda sin cubrir, de 0 a 1. */
    public function uncovered(): float
    {
        if ($this->uncoveredFrom === null) {
            return 0.0;
        }
        $days = $this->uncoveredFrom->daysInMonth;

        return ($days - $this->uncoveredFrom->day + 1) / $days;
    }
}
