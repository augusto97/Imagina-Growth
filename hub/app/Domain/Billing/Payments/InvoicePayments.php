<?php

declare(strict_types=1);

namespace App\Domain\Billing\Payments;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Gateways\GatewayCharge;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Jobs\CloseCheckoutsJob;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Subscriptions\SettleSubscription;
use App\Domain\Billing\Subscriptions\SubscriptionNotifier;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Pagar una factura suelta (0.74.0, modulos.md M21): la persona abre la pasarela desde el panel, el correo, el PDF o la
 * página pública, y al pagar la factura queda pagada sola. Vale el valor exacto y la moneda de la factura; lo demás queda
 * por revisar. Un pago aprobado solo lo cambia una devolución (`BillingPayment::keeps`).
 */
final class InvoicePayments
{
    public function __construct(
        private readonly BillingGateways $gateways, private readonly InvoiceLifecycle $invoices, private readonly PaymentReviews $reviews,
        private readonly SettleSubscription $settle, private readonly SubscriptionNotifier $notifier, private readonly RecordAuditLog $audit,
    ) {}

    /** @return list<BillingGateway> con qué se puede pagar */
    public function options(BillingInvoice $invoice): array
    {
        return $this->payable($invoice) ? $this->gateways->forCurrency($invoice->currency) : [];
    }

    /**
     * ¿Se puede pagar por su cuenta? No mientras la pasarela sigue intentando cobrar esa misma factura con la suscripción: se
     * pagaría dos veces.
     */
    public function payable(BillingInvoice $invoice): bool
    {
        if (! in_array($invoice->status, BillingInvoice::OPEN, true) || Decimal::equals((string) $invoice->total, '0')) {
            return false;
        }

        return ! InvoiceLink::retrying($invoice);
    }

    /**
     * Abre la pasarela para esa factura.
     *
     * @return string a dónde va la persona
     *
     * @throws BillingGatewayException
     */
    public function start(BillingInvoice $invoice, string $provider): string
    {
        $gateway = collect($this->options($invoice))->first(fn (BillingGateway $g) => $g->name() === $provider);
        if ($gateway === null) {
            throw new BillingGatewayException(__('Esta factura no se puede pagar con ese medio.'), 'not_configured');
        }
        $checkout = $gateway->createCheckout($invoice, BillingUrls::invoice($invoice).'?volver='.$provider);
        $opened = BillingPayment::query()->create([
            'account_id' => $invoice->account_id, 'invoice_id' => $invoice->id, 'provider' => $provider, 'kind' => BillingPayment::CHECKOUT,
            'external_id' => $checkout['external_id'], 'status' => 'started', 'amount' => $invoice->total, 'currency' => $invoice->currency, 'test' => $gateway->test(),
        ]);

        // Un solo enlace abierto por factura: con dos, alguien la paga dos veces.
        CloseCheckoutsJob::for($invoice, $opened);

        return $checkout['url'];
    }

    /**
     * Consulta en la pasarela los pagos de esta factura y los aplica: al volver la persona, con un aviso y en la revisión de
     * cada hora.
     *
     * @throws BillingGatewayException|LockTimeoutException
     */
    public function refresh(BillingInvoice $invoice, ?string $provider = null): void
    {
        $checkouts = BillingPayment::query()->where('invoice_id', $invoice->id)->where('kind', BillingPayment::CHECKOUT)
            ->when($provider !== null, fn ($q) => $q->where('provider', $provider))->where('created_at', '>=', now()->subDays((int) config('igr-plans.subscriptions.payment_check_days', 15)))
            ->latest('id')->limit(10)->get();
        // En Mercado Pago los pagos se buscan por la factura: basta una consulta. En PayPal, por cada orden.
        foreach ($checkouts->unique(fn (BillingPayment $p) => $p->provider === BillingGateway::MERCADOPAGO ? $p->provider : $p->external_id) as $checkout) {
            $this->refreshOne($invoice, $checkout);
        }
    }

    /** @throws BillingGatewayException|LockTimeoutException */
    public function refreshOne(BillingInvoice $invoice, BillingPayment $checkout): void
    {
        foreach ($this->gateways->get($checkout->provider)->invoicePayments($invoice->refresh(), $checkout->external_id) as $charge) {
            $this->apply($invoice, $checkout->provider, $charge);
        }
    }

    /**
     * Aplica un pago a su factura, una sola vez por su id y todo o nada: si algo falla a mitad de camino, el pago no queda
     * anotado y la próxima revisión lo aplica completo.
     *
     * @throws LockTimeoutException
     */
    public function apply(BillingInvoice $invoice, string $provider, GatewayCharge $charge): void
    {
        Cache::lock('igr:billing:invoice:'.$invoice->id, 60)->block(15, fn () => DB::transaction(function () use ($invoice, $provider, $charge): void {
            // Bloqueada: el cobro automático puede estar pagándola en este mismo momento.
            BillingInvoice::query()->whereKey($invoice->id)->lockForUpdate()->value('id');
            $invoice->refresh();
            $kind = $provider === BillingGateway::PAYPAL ? BillingPayment::CHECKOUT : BillingPayment::PAYMENT;
            $payment = BillingPayment::query()->where(['provider' => $provider, 'kind' => $kind, 'external_id' => $charge->id])->first();
            if ($payment !== null && $payment->keeps($charge->status)) {
                $this->reviews->partial($payment, $charge->refunded);

                return;
            }
            $before = $payment?->status;
            $payment ??= new BillingPayment([
                'account_id' => $invoice->account_id, 'invoice_id' => $invoice->id, 'provider' => $provider, 'kind' => $kind, 'external_id' => $charge->id,
                'test' => $this->gateways->get($provider)->test(),
            ]);
            $payment->forceFill([
                'payment_id' => $charge->paymentId, 'status' => $charge->status, 'amount' => Decimal::of($charge->amount), 'currency' => $charge->currency,
                'method' => $charge->method, 'detail' => $charge->status === GatewayCharge::REJECTED ? $charge->detail : null,
                'paid_at' => $charge->approved() ? ($charge->at ?? now()) : $payment->paid_at,
            ])->save();
            if ($charge->status === GatewayCharge::REVERSED) {
                if ($before === GatewayCharge::APPROVED) {
                    $this->reviews->reversed($payment);
                }

                return;
            }
            if ($charge->approved()) {
                $this->approved($invoice, $payment, $charge);
                $this->reviews->partial($payment, $charge->refunded);
            }
        }));
    }

    private function approved(BillingInvoice $invoice, BillingPayment $payment, GatewayCharge $charge): void
    {
        if (abs((float) $charge->amount - (float) $invoice->total) > 0.01 || $charge->currency !== $invoice->currency) {
            $this->reviews->flag($payment, PaymentReviews::MISMATCH);

            return;
        }
        if (! in_array($invoice->status, ['draft', ...BillingInvoice::OPEN], true)) {
            $this->reviews->flag($payment, PaymentReviews::DUPLICATE);

            return;
        }
        $this->invoices->markPaid($invoice, $charge->at);
        $this->audit->handle('billing.invoice_paid_online', $invoice, ['number' => $invoice->number, 'provider' => $payment->provider, 'total' => $invoice->currency.' '.$invoice->total], null, $invoice->account_id);
        $this->settle->invoice($invoice);
        $this->notifier->paid($invoice, $payment, null);
    }
}
