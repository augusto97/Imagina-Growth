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
use App\Domain\Billing\Payments\RejectionText;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\EvaluateBillingStatus;
use App\Domain\Workspaces\Models\Account;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
 * - **Devuelto:** la factura queda como devuelta y se le avisa a la plataforma. Es lo único que cambia un cobro aprobado
 *   (`BillingPayment::keeps`).
 *
 * El mismo dinero puede llegar con dos ids: el de la cuota y, si Mercado Pago no entrega las cuotas, el del pago. Por eso se
 * busca primero por el pago (0.74.1).
 */
final class RecordSubscriptionCharge
{
    /** Más que lo que tardan los reintentos de un cobro y menos que un mes. */
    private const RETRY_DAYS = 20;

    public function __construct(
        private readonly IssueInvoice $issue, private readonly InvoiceLifecycle $invoices, private readonly SubscriptionNotifier $notifier,
        private readonly PaymentReviews $reviews, private readonly SettleSubscription $settle, private readonly EvaluateBillingStatus $status,
    ) {}

    /** Todo o nada: si algo falla a mitad de camino, el cobro no queda anotado y la próxima revisión lo aplica completo. */
    public function handle(BillingSubscription $subscription, GatewayCharge $charge): void
    {
        DB::transaction(fn () => $this->record($subscription, $charge));
    }

    private function record(BillingSubscription $subscription, GatewayCharge $charge): void
    {
        $payment = $this->known($subscription, $charge);
        if ($payment !== null) {
            $charge = $charge->withId($payment->external_id);
        }
        $status = $charge->status === GatewayCharge::RETRYING ? GatewayCharge::REJECTED : $charge->status;
        if ($payment !== null && $payment->keeps($status)) {
            $this->reviews->partial($payment, $charge->refunded);

            return;
        }
        $before = $payment?->status;
        $payment ??= new BillingPayment([
            'account_id' => $subscription->account_id, 'subscription_id' => $subscription->id, 'provider' => $subscription->provider,
            'kind' => BillingPayment::CHARGE, 'external_id' => $charge->id, 'test' => $subscription->test,
        ]);
        $payment->forceFill([
            'payment_id' => $charge->paymentId, 'status' => $status, 'amount' => Decimal::of($charge->amount), 'currency' => $charge->currency !== '' ? $charge->currency : $subscription->currency,
            'method' => $charge->method ?? $payment->method, 'detail' => $status === GatewayCharge::REJECTED ? $charge->detail : null,
            'paid_at' => $status === GatewayCharge::APPROVED ? ($charge->at ?? now()) : $payment->paid_at,
        ])->save();

        match ($status) {
            GatewayCharge::APPROVED => $this->approved($subscription, $charge, $payment),
            GatewayCharge::REJECTED => $subscription->live() ? $this->failed($subscription, $charge->id, $charge->at ?? CarbonImmutable::now(), $charge->status === GatewayCharge::RETRYING, $charge->detail) : null,
            GatewayCharge::REVERSED => $before === GatewayCharge::APPROVED ? $this->reviews->reversed($payment) : null,
            default => null,
        };
        if ($status === GatewayCharge::APPROVED) {
            $this->reviews->partial($payment, $charge->refunded);
        }
    }

    /**
     * Lo que dice el pago de un cobro que ya se conoce (la cuota no siempre trae la devolución, ni nunca la de una parte).
     *
     * @return bool false: cambió algo que hay que mirar en la suscripción
     */
    public function payment(BillingPayment $known, GatewayCharge $payment): bool
    {
        return DB::transaction(function () use ($known, $payment): bool {
            $row = BillingPayment::query()->lockForUpdate()->findOrFail($known->id);
            if ($row->keeps($payment->status)) {
                $this->reviews->partial($row, $payment->refunded);

                return true;
            }
            if ($row->status !== GatewayCharge::APPROVED) {
                return false;
            }
            $row->forceFill(['status' => GatewayCharge::REVERSED])->save();
            $this->reviews->reversed($row);

            return true;
        });
    }

    private function known(BillingSubscription $subscription, GatewayCharge $charge): ?BillingPayment
    {
        $rows = fn () => BillingPayment::query()->where('provider', $subscription->provider)->where('kind', BillingPayment::CHARGE);
        $same = $charge->paymentId !== null ? $rows()->where('payment_id', $charge->paymentId)->first() : null;
        if ($same === null) {
            return $rows()->where('external_id', $charge->id)->first();
        }
        // Se había anotado con el id del pago y ya se conoce la cuota: queda con el de la cuota.
        if ($same->external_id === $charge->paymentId && $charge->id !== $charge->paymentId && ! $rows()->where('external_id', $charge->id)->exists()) {
            BillingInvoice::query()->where('subscription_id', $subscription->id)->where('charge_id', $same->external_id)->update(['charge_id' => $charge->id]);
            $same->forceFill(['external_id' => $charge->id])->save();
        }

        return $same;
    }

    /** El cobro falló: la factura del periodo queda por pagar (una sola vez) y se le avisa al dueño. */
    public function failed(BillingSubscription $subscription, ?string $chargeId, CarbonImmutable $at, bool $retrying, ?string $detail = null): void
    {
        DB::transaction(fn () => $this->fail($subscription, $chargeId, $at, $retrying, $detail));
    }

    private function fail(BillingSubscription $subscription, ?string $chargeId, CarbonImmutable $at, bool $retrying, ?string $detail): void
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
        $this->notifier->chargeFailed($subscription, $invoice, RejectionText::for($detail));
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
            $subscription->forceFill(['last_charge_at' => $at, 'missing_since' => null])->save();
        }
        $this->settle->handle($subscription);
        // El primer cobro termina la prueba, también si ya se había vencido y la cuenta estaba en gracia (0.81.0).
        BillingStatus::endTrial($subscription->account_id);
        $this->status->handle(Account::query()->findOrFail($subscription->account_id), settled: true);
        if (! $subscription->live() && $subscription->cancelled_at !== null && $at->greaterThan($subscription->cancelled_at)) {
            // Se cobró después de terminarla: hay que mirar si se devuelve.
            $this->reviews->flag($payment, PaymentReviews::AFTER_CANCEL);
        }
        $this->notifier->paid($first, $payment, $subscription);
    }

    /**
     * Las facturas que paga este cobro, si ya existían. Mercado Pago dice cuál cobro es; PayPal cobra primero lo atrasado, y
     * un cobro del que solo se conoce el pago también. Quedan bloqueadas: alguien puede estar pagándolas por fuera.
     *
     * @return Collection<int, BillingInvoice>
     */
    private function pays(BillingSubscription $subscription, GatewayCharge $charge): Collection
    {
        if ($subscription->provider === BillingGateway::PAYPAL || $charge->id === $charge->paymentId) {
            return $this->open($subscription);
        }

        return $this->locked(BillingInvoice::query()->where('subscription_id', $subscription->id)->where('charge_id', $charge->id), [...BillingInvoice::OPEN, 'paid']);
    }

    /** @return Collection<int, BillingInvoice> */
    private function open(BillingSubscription $subscription): Collection
    {
        return $this->locked(BillingInvoice::query()->where('subscription_id', $subscription->id)->where('source', BillingInvoice::SUBSCRIPTION), BillingInvoice::OPEN);
    }

    /**
     * Las bloquea por su id (y no por la consulta, que en MariaDB también bloquea el hueco donde otra cuenta va a insertar) y
     * vuelve a mirar su estado ya bloqueadas.
     *
     * @param  Builder<BillingInvoice>  $query
     * @param  list<string>  $statuses
     * @return Collection<int, BillingInvoice>
     */
    private function locked(Builder $query, array $statuses): Collection
    {
        $ids = $query->whereIn('status', $statuses)->pluck('id');

        return $ids->isEmpty() ? new Collection
            : BillingInvoice::query()->whereKey($ids)->orderBy('period')->lockForUpdate()->get()->whereIn('status', $statuses)->values();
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
