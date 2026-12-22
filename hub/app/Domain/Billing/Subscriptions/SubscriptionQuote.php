<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use Carbon\CarbonImmutable;

/** Lo que pasaría al suscribirse: cuánto, cuándo se cobra, desde cuándo rige el plan y qué se cobra aparte. */
final readonly class SubscriptionQuote
{
    /** @param list<array{concept: string, quantity: int, unit_price: string}> $lines */
    public function __construct(
        public Plan $plan,
        public string $cycle,
        public string $provider,
        public string $currency,
        /** Lo que cobra la pasarela cada vez. */
        public string $amount,
        public int $months,
        public int $businesses,
        public int $extras,
        public array $lines,
        /** Primer cobro; null: al autorizar. */
        public ?CarbonImmutable $startAt,
        /** Desde cuándo rige el plan; null: al autorizar. */
        public ?CarbonImmutable $applyAt,
        /** Por qué no se cobra ya: invoice | subscription | trial. */
        public ?string $paidBy,
        /** La diferencia de lo que queda del periodo pagado, si sube de plan. */
        public ?string $adjustment,
        public ?BillingSubscription $replaces,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'plan_id' => $this->plan->id, 'plan' => $this->plan->name, 'cycle' => $this->cycle, 'provider' => $this->provider,
            'currency' => $this->currency, 'amount' => $this->amount, 'months' => $this->months, 'businesses' => $this->businesses, 'extras' => $this->extras,
            'lines' => $this->lines, 'start_at' => $this->startAt?->toIso8601String(), 'apply_at' => $this->applyAt?->toIso8601String(),
            'paid_by' => $this->paidBy, 'adjustment' => $this->adjustment, 'replaces' => $this->replaces !== null,
        ];
    }
}
