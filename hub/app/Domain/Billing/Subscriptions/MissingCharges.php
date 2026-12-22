<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Suscripciones activas sin el cobro que les tocaba (0.74.1). Que la pasarela diga «activa» no quiere decir que esté al día:
 * si no cobra ni avisa que falló, el cliente seguiría usando el plan sin pagar y nadie se enteraría.
 *
 * Se mide desde el último cobro que se conoce, bueno o malo: cada uno deja su factura.
 */
final class MissingCharges
{
    /**
     * Marca las que llevan varios días de atraso y desmarca las que ya no.
     *
     * @return Collection<int, BillingSubscription> las que se acaban de marcar
     */
    public function mark(): Collection
    {
        $limit = CarbonImmutable::now()->subDays((int) config('igr-plans.subscriptions.missing_days', 5));
        $subscriptions = BillingSubscription::query()->where('status', BillingSubscription::ACTIVE)->get();
        $last = BillingInvoice::query()->whereIn('subscription_id', $subscriptions->pluck('id'))->where('source', BillingInvoice::SUBSCRIPTION)
            ->groupBy('subscription_id')->selectRaw('subscription_id, max(created_at) as at')->pluck('at', 'subscription_id');
        $new = new Collection;
        foreach ($subscriptions as $subscription) {
            $at = $last->get($subscription->id);
            $due = $at !== null ? CarbonImmutable::parse((string) $at)->addMonthsNoOverflow($subscription->months) : ($subscription->start_at ?? $subscription->activated_at)?->toImmutable();
            $late = $due !== null && $due->lessThan($limit);
            if ($late && $subscription->missing_since === null) {
                $subscription->forceFill(['missing_since' => $due])->save();
                $new->push($subscription);
            } elseif (! $late && $subscription->missing_since !== null) {
                $subscription->forceFill(['missing_since' => null])->save();
            }
        }

        return $new;
    }
}
