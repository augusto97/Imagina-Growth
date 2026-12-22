<?php

declare(strict_types=1);

namespace App\Domain\Billing\Payments;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\GatewayCharge;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Subscriptions\RecordSubscriptionCharge;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * De quién es un pago leído en la pasarela (0.74.1): de una factura, de una suscripción o de otra cosa que se vende con la
 * misma cuenta, que se ignora. Lo usan el aviso de un pago, el de un contracargo y la revisión de la cuenta
 * (`ReconcilePayments`): los tres terminan en lo mismo.
 */
final class RoutePayment
{
    public function __construct(
        private readonly InvoicePayments $payments, private readonly RecordSubscriptionCharge $charges, private readonly SyncSubscription $sync,
    ) {}

    /** @throws BillingGatewayException|LockTimeoutException */
    public function handle(BillingGateway $gateway, GatewayCharge $payment): void
    {
        $known = BillingPayment::query()->where(['provider' => $gateway->name(), 'kind' => BillingPayment::CHARGE, 'payment_id' => $payment->id])->first();
        if ($known !== null && $this->charges->payment($known, $payment)) {
            return;
        }
        $invoice = $known === null ? BillingInvoice::findByPublicId($payment->reference) : null;
        if ($invoice !== null) {
            $this->payments->apply($invoice, $gateway->name(), $payment);

            return;
        }
        $subscription = $this->subscription($gateway, $payment, $known);
        if ($subscription !== null) {
            $this->sync->handle($subscription, $payment->at?->subDays(2));
        }
    }

    private function subscription(BillingGateway $gateway, GatewayCharge $payment, ?BillingPayment $known): ?BillingSubscription
    {
        if ($known?->subscription_id !== null) {
            return BillingSubscription::query()->find($known->subscription_id);
        }
        $ours = BillingSubscription::findByPublicId($payment->reference);
        if ($ours !== null) {
            return $ours;
        }
        $external = $gateway->subscriptionOfPayment($payment);

        return $external !== null ? BillingSubscription::query()->where('provider', $gateway->name())->where('external_id', $external)->first() : null;
    }
}
