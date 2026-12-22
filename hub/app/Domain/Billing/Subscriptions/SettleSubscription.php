<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Una suscripción con un pago pendiente vuelve a estar al día cuando ya no le quedan facturas abiertas (0.74.0). */
final class SettleSubscription
{
    public function __construct(private readonly BillingGateways $gateways) {}

    public function handle(BillingSubscription $subscription): void
    {
        $open = BillingInvoice::query()->where('subscription_id', $subscription->id)->where('source', BillingInvoice::SUBSCRIPTION)->whereIn('status', BillingInvoice::OPEN)->exists();
        if (! $open && $subscription->status === BillingSubscription::PAST_DUE) {
            $subscription->forceFill(['status' => BillingSubscription::ACTIVE, 'failed_at' => null, 'retrying' => false])->save();
        }
    }

    /**
     * Pagaron por fuera (o la plataforma anuló) lo que la suscripción no pudo cobrar: que la pasarela no lo cobre otra vez
     * junto con el siguiente.
     */
    public function invoice(BillingInvoice $invoice): void
    {
        if ($invoice->source !== BillingInvoice::SUBSCRIPTION || $invoice->subscription_id === null) {
            return;
        }
        $subscription = BillingSubscription::query()->live()->find($invoice->subscription_id);
        if ($subscription === null) {
            return;
        }
        $this->handle($subscription);
        DB::afterCommit(fn () => $this->forgive($subscription));
    }

    private function forgive(BillingSubscription $subscription): void
    {
        try {
            $this->gateways->get($subscription->provider)->forgive($subscription);
        } catch (BillingGatewayException $e) {
            // Si PayPal lo suma al siguiente cobro, la diferencia queda «por revisar» para devolverla.
            Log::warning('igr.billing.forgive_failed', ['subscription' => $subscription->id, 'reason' => $e->reason]);
        }
    }
}
