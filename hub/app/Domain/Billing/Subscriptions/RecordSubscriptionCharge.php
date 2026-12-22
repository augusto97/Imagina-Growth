<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\GatewayCharge;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Payments\PaymentReviews;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Workspaces\Models\Account;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Un cobro de una suscripción (0.74.0), aplicado una sola vez por su id:
 *
 * - **Aprobado:** su factura queda pagada. Si el cobro ya había fallado, es la factura que quedó pendiente; si no, se crea
 *   una pagada con el recibo.
 * - **Fallido:** queda una factura enviada con unos días para pagarla, y la suscripción «con un pago pendiente». Sigue el
 *   camino de cualquier factura: vencida, gracia y pausa del marketing (`EvaluateBillingStatus`).
 * - **PayPal** suma lo que no pudo cobrar al siguiente: un solo cobro puede pagar la pendiente y la nueva.
 * - **Devuelto:** la factura queda como devuelta y se le avisa a la plataforma.
 */
final class RecordSubscriptionCharge
{
    /** Más que lo que tardan los reintentos de un cobro y menos que un mes. */
    private const RETRY_DAYS = 20;

    public function __construct(
        private readonly IssueInvoice $issue, private readonly InvoiceLifecycle $invoices, private readonly SubscriptionNotifier $notifier,
        private readonly PaymentReviews $reviews, private readonly SettleSubscription $settle,
    ) {}

    /** Todo o nada: si algo falla a mitad de camino, el cobro no queda anotado y la próxima revisión lo aplica completo. */
    public function handle(BillingSubscription $subscription, GatewayCharge $charge): void
    {
        DB::transaction(fn () => $this->record($subscription, $charge));
    }

    private function record(BillingSubscription $subscription, GatewayCharge $charge): void
    {
        $payment = BillingPayment::query()->where(['provider' => $subscription->provider, 'kind' => BillingPayment::CHARGE, 'external_id' => $charge->id])->first();
        $status = $charge->status === GatewayCharge::RETRYING ? GatewayCharge::REJECTED : $charge->status;
        if ($payment !== null && $payment->status === $status) {
            return;
        }
        $before = $payment?->status;
        $payment ??= new BillingPayment([
            'account_id' => $subscription->account_id, 'subscription_id' => $subscription->id, 'provider' => $subscription->provider,
            'kind' => BillingPayment::CHARGE, 'external_id' => $charge->id, 'test' => $subscription->test,
        ]);
        $payment->forceFill([
            'payment_id' => $charge->paymentId, 'status' => $status, 'amount' => Decimal::of($charge->amount), 'currency' => $charge->currency !== '' ? $charge->currency : $subscription->currency,
            'method' => $charge->method, 'paid_at' => $status === GatewayCharge::APPROVED ? ($charge->at ?? now()) : $payment->paid_at,
        ])->save();

        match ($status) {
            GatewayCharge::APPROVED => $this->approved($subscription, $charge, $payment),
            GatewayCharge::REJECTED => $subscription->live() ? $this->failed($subscription, $charge->id, $charge->at ?? CarbonImmutable::now(), $charge->status === GatewayCharge::RETRYING) : null,
            GatewayCharge::REVERSED => $before === GatewayCharge::APPROVED ? $this->reviews->reversed($payment) : null,
            default => null,
        };
    }

    /** El cobro falló: la factura del periodo queda por pagar (una sola vez) y se le avisa al dueño. */
    public function failed(BillingSubscription $subscription, ?string $chargeId, CarbonImmutable $at, bool $retrying): void
    {
        DB::transaction(fn () => $this->fail($subscription, $chargeId, $at, $retrying));
    }

    private function fail(BillingSubscription $subscription, ?string $chargeId, CarbonImmutable $at, bool $retrying): void
    {
        $invoices = BillingInvoice::query()->where('subscription_id', $subscription->id)->where('source', BillingInvoice::SUBSCRIPTION);
        // PayPal no da un id para el cobro que falló: sus reintentos (10 días) son del mismo periodo.
        $known = $chargeId !== null
            ? $invoices->where('charge_id', $chargeId)->first()
            : $invoices->where(fn ($q) => $q->whereIn('status', BillingInvoice::OPEN)
                ->orWhere(fn ($w) => $w->whereNull('charge_id')->where('created_at', '>=', $at->subDays(self::RETRY_DAYS))))->latest('id')->first();
        if ($known !== null && ! in_array($known->status, BillingInvoice::OPEN, true)) {
            return; // Ya la pagaron por fuera o se anuló: ese periodo está resuelto.
        }
        $subscription->forceFill(['status' => BillingSubscription::PAST_DUE, 'failed_at' => $subscription->failed_at ?? $at, 'retrying' => $retrying])->save();
        if ($known !== null) {
            return;
        }
        $account = Account::query()->findOrFail($subscription->account_id);
        $invoice = $this->issue->handle(
            $account, $this->nextPeriod($subscription, $at), $subscription->lines, $subscription->currency,
            CarbonImmutable::now()->addDays((int) config('igr-plans.subscriptions.failed_due_days', 7))->endOfDay(),
            months: $subscription->months, businesses: $subscription->businesses,
            origin: ['source' => BillingInvoice::SUBSCRIPTION, 'subscription_id' => $subscription->id, 'charge_id' => $chargeId, 'status' => 'sent', 'sent_at' => now()],
        );
        $this->notifier->chargeFailed($subscription, $invoice);
    }

    private function approved(BillingSubscription $subscription, GatewayCharge $charge, BillingPayment $payment): void
    {
        $at = $charge->at ?? CarbonImmutable::now();
        $left = Decimal::of($charge->amount);
        $first = null;

        foreach ($this->pays($subscription, $charge) as $invoice) {
            if ($invoice->status === 'paid') {
                // La pagaron por fuera mientras la pasarela insistía: el mismo mes se cobró dos veces.
                $payment->forceFill(['invoice_id' => $invoice->id])->save();
                $this->reviews->flag($payment, PaymentReviews::DUPLICATE);

                return;
            }
            if ((float) $invoice->total > (float) $left + 0.01) {
                break;
            }
            $this->invoices->markPaid($invoice, $at);
            $first ??= $invoice;
            $left = Decimal::sub($left, (string) $invoice->total);
        }
        if ($first === null || (float) $left >= (float) $subscription->amount - 0.01) {
            $new = $this->issuePaid($subscription, $charge, $first === null ? $left : (string) $subscription->amount, $at);
            $left = Decimal::sub($left, (string) $new->total);
            $first ??= $new;
        }
        $payment->forceFill(['invoice_id' => $first->id])->save();
        if ((float) $left > 0.01) {
            $this->reviews->flag($payment, PaymentReviews::UNAPPLIED);
        }

        if ($subscription->last_charge_at === null || $subscription->last_charge_at->lessThan($at)) {
            $subscription->forceFill(['last_charge_at' => $at])->save();
        }
        $this->settle->handle($subscription);
        // El primer cobro termina la prueba.
        DB::table('accounts')->where('id', $subscription->account_id)->where('billing_status', BillingStatus::TRIAL)->update(['billing_status' => BillingStatus::ACTIVE, 'updated_at' => now()]);
        if (! $subscription->live() && $subscription->cancelled_at !== null && $at->greaterThan($subscription->cancelled_at)) {
            // Se cobró después de terminarla: hay que mirar si se devuelve.
            $this->reviews->flag($payment, PaymentReviews::AFTER_CANCEL);
        }
        $this->notifier->paid($first, $payment, $subscription);
    }

    /**
     * Las facturas que paga este cobro, si ya existían. Mercado Pago dice cuál cobro es; PayPal cobra primero lo atrasado.
     *
     * @return Collection<int, BillingInvoice>
     */
    private function pays(BillingSubscription $subscription, GatewayCharge $charge): Collection
    {
        if ($subscription->provider === BillingGateway::PAYPAL) {
            return $this->open($subscription);
        }

        return BillingInvoice::query()->where('subscription_id', $subscription->id)->where('charge_id', $charge->id)
            ->whereIn('status', [...BillingInvoice::OPEN, 'paid'])->get();
    }

    /** @return Collection<int, BillingInvoice> */
    private function open(BillingSubscription $subscription): Collection
    {
        return BillingInvoice::query()->where('subscription_id', $subscription->id)->where('source', BillingInvoice::SUBSCRIPTION)
            ->whereIn('status', BillingInvoice::OPEN)->orderBy('period')->get();
    }

    private function issuePaid(BillingSubscription $subscription, GatewayCharge $charge, string $amount, CarbonImmutable $at): BillingInvoice
    {
        $account = Account::query()->findOrFail($subscription->account_id);
        // Si cobró otro valor (lo cambiaron en la pasarela), la factura dice lo que de verdad se pagó.
        $lines = abs((float) $amount - (float) $subscription->amount) < 0.01 ? $subscription->lines
            : [['concept' => (string) ($subscription->lines[0]['concept'] ?? $subscription->plan_id), 'quantity' => 1, 'unit_price' => $amount]];

        return $this->issue->handle(
            $account, $this->nextPeriod($subscription, $at), $lines, $subscription->currency, $at, months: $subscription->months, businesses: $subscription->businesses,
            origin: ['source' => BillingInvoice::SUBSCRIPTION, 'subscription_id' => $subscription->id, 'charge_id' => $charge->id, 'status' => 'paid', 'paid_at' => $at, 'sent_at' => now()],
        );
    }

    /** El mes que sigue al último facturado: un cobro que entra unos días después no se salta un mes. */
    private function nextPeriod(BillingSubscription $subscription, CarbonImmutable $at): string
    {
        $last = BillingInvoice::query()->where('subscription_id', $subscription->id)->where('source', BillingInvoice::SUBSCRIPTION)
            ->where('status', '!=', 'void')->orderByDesc('period')->first();

        return $last === null ? $at->format('Y-m') : CarbonImmutable::parse($last->paidUntil().'-01')->addMonthNoOverflow()->format('Y-m');
    }
}
