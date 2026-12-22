<?php

declare(strict_types=1);

namespace App\Domain\Billing\Jobs;

use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\GatewayEvent;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Payments\InvoicePayments;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Un aviso de Mercado Pago o PayPal sobre un cobro de la plataforma (0.74.0): solo dice qué mirar. Aquí se busca de quién es
 * y se consulta en la pasarela. Lo que no es nuestro (la misma cuenta puede vender otras cosas) se ignora.
 */
final class ProcessBillingEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 90;

    public function __construct(public readonly string $provider, public readonly string $kind, public readonly string $externalId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(BillingGateways $gateways, SyncSubscription $sync, InvoicePayments $payments): void
    {
        $gateway = $gateways->get($this->provider);
        if (! $gateway->configured()) {
            return;
        }
        match ($this->kind) {
            GatewayEvent::SUBSCRIPTION => $this->subscription($this->externalId, $sync),
            GatewayEvent::CHARGE => $this->charge($gateway, $sync),
            GatewayEvent::PAYMENT => $this->payment($gateway, $sync, $payments),
            GatewayEvent::ORDER => $this->order($this->externalId, $payments),
            default => null,
        };
    }

    private function subscription(?string $externalId, SyncSubscription $sync): void
    {
        $subscription = $externalId !== null ? BillingSubscription::query()->where('provider', $this->provider)->where('external_id', $externalId)->first() : null;
        if ($subscription !== null) {
            $sync->handle($subscription);
        }
    }

    private function charge(BillingGateway $gateway, SyncSubscription $sync): void
    {
        $known = BillingPayment::query()->where(['provider' => $this->provider, 'kind' => BillingPayment::CHARGE, 'external_id' => $this->externalId])->first();
        if ($known !== null) {
            $this->known($known, $sync);

            return;
        }
        $this->subscription($gateway->subscriptionOfCharge($this->externalId), $sync);
    }

    private function payment(BillingGateway $gateway, SyncSubscription $sync, InvoicePayments $payments): void
    {
        if ($this->provider === BillingGateway::PAYPAL) {
            // La devolución de una orden dice cuál pago fue.
            $row = BillingPayment::query()->where('provider', $this->provider)->where('payment_id', $this->externalId)->first();
            $this->order($row?->external_id, $payments);

            return;
        }
        // El cobro de una suscripción también avisa como pago: el nuestro ya se conoce por su id.
        $known = BillingPayment::query()->where(['provider' => $this->provider, 'kind' => BillingPayment::CHARGE, 'payment_id' => $this->externalId])->first();
        if ($known !== null) {
            $this->known($known, $sync);

            return;
        }
        $payment = $gateway->payment($this->externalId);
        $invoice = $payment !== null ? BillingInvoice::findByPublicId($payment->reference) : null;
        if ($payment !== null && $invoice !== null) {
            $payments->apply($invoice, $this->provider, $payment);

            return;
        }
        $subscription = $payment !== null ? BillingSubscription::findByPublicId($payment->reference) : null;
        if ($subscription !== null) {
            $sync->handle($subscription);
        }
    }

    private function order(?string $orderId, InvoicePayments $payments): void
    {
        $checkout = $orderId !== null ? BillingPayment::query()->where(['provider' => $this->provider, 'kind' => BillingPayment::CHECKOUT, 'external_id' => $orderId])->first() : null;
        $invoice = $checkout?->invoice_id !== null ? BillingInvoice::query()->find($checkout->invoice_id) : null;
        if ($invoice !== null) {
            $payments->refreshOne($invoice, $checkout);
        }
    }

    /** Un cobro que ya conocemos: puede ser una devolución de hace meses, así que se mira desde su fecha. */
    private function known(BillingPayment $payment, SyncSubscription $sync): void
    {
        $subscription = $payment->subscription_id !== null ? BillingSubscription::query()->find($payment->subscription_id) : null;
        if ($subscription !== null) {
            $sync->handle($subscription, $payment->paid_at?->toImmutable()->subDays(2));
        }
    }
}
