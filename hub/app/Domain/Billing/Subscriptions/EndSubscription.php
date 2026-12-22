<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Plans\AssignPlan;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Terminar una suscripción (0.74.0). Lo primero es que la pasarela no cobre más: si alguien la cancela y la pasarela no
 * responde, no se da por cancelada; si la termina el sistema, queda anotado y la revisión de cada hora lo vuelve a pedir
 * hasta que lo confirme (`provider_ended_at`).
 *
 * `cancel_mode`: `invoices` sigue con el plan y paga cada factura; `plan` deja el plan cuando termina lo pagado.
 */
final class EndSubscription
{
    public function __construct(
        private readonly BillingGateways $gateways, private readonly InvoiceLifecycle $invoices, private readonly AssignPlan $plans,
        private readonly SubscriptionNotifier $notifier, private readonly RecordAuditLog $audit,
    ) {}

    /** Lo pide una persona. Si la pasarela no lo confirma, la excepción le llega y nada cambia. */
    public function cancel(BillingSubscription $subscription, string $mode, string $reason, ?User $actor): void
    {
        $this->gateways->get($subscription->provider)->cancelSubscription($subscription);
        $subscription->forceFill(['provider_ended_at' => now()])->save();
        if ($subscription->status === BillingSubscription::PENDING) {
            $subscription->forceFill(['status' => BillingSubscription::EXPIRED, 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();

            return;
        }
        $this->close($subscription, $mode, $reason);
        $this->audit->handle('billing.subscription_cancelled', $subscription, ['plan' => $subscription->plan_id, 'provider' => $subscription->provider, 'mode' => $mode], $subscription->workspace_id, $subscription->account_id, $actor?->id);
        $this->notifier->ended($subscription);
    }

    /** La terminó la pasarela, la reemplazó otra o el negocio cerró. */
    public function system(BillingSubscription $subscription, string $reason, bool $notify = true): void
    {
        $this->close($subscription, BillingSubscription::TO_INVOICES, $reason);
        $this->stopProvider($subscription);
        $this->audit->handle('billing.subscription_ended', $subscription, ['plan' => $subscription->plan_id, 'provider' => $subscription->provider, 'reason' => $reason], $subscription->workspace_id, $subscription->account_id);
        if ($notify) {
            $this->notifier->ended($subscription);
        }
    }

    /** Nadie la autorizó (o empezó otra). */
    public function expire(BillingSubscription $subscription): void
    {
        $subscription->forceFill(['status' => BillingSubscription::EXPIRED, 'cancelled_at' => now(), 'cancel_reason' => 'expired'])->save();
        $this->stopProvider($subscription);
    }

    /** Pide a la pasarela que no cobre más. Si no se puede ahora, la revisión de cada hora insiste. */
    public function stopProvider(BillingSubscription $subscription): bool
    {
        try {
            $this->gateways->get($subscription->provider)->cancelSubscription($subscription);
            $subscription->forceFill(['provider_ended_at' => now()])->save();

            return true;
        } catch (BillingGatewayException $e) {
            Log::warning('igr.billing.subscription_cancel_failed', ['subscription' => $subscription->id, 'provider' => $subscription->provider, 'reason' => $e->reason]);

            return false;
        }
    }

    /** Terminó lo pagado y el dueño dejó el plan: vuelve al plan gratuito por defecto. */
    public function endPlan(BillingSubscription $subscription): void
    {
        $account = Account::query()->find($subscription->account_id);
        $free = PlanCatalog::defaultPlanId();
        if ($account !== null && $free !== null && $account->plan_id === $subscription->plan_id && BillingSubscription::liveFor($account->id) === null) {
            $this->plans->handle($account, $free, null, PlanPricing::MONTHLY);
        }
        $subscription->forceFill(['plan_ended_at' => now()])->save();
    }

    private function close(BillingSubscription $subscription, string $mode, string $reason): void
    {
        $until = match (true) {
            $subscription->status !== BillingSubscription::PAST_DUE => $subscription->paidThrough(),
            // Con el último cobro pendiente: esa factura paga su periodo, si sigue con el plan.
            $mode === BillingSubscription::TO_INVOICES && $reason !== 'replaced' => $subscription->failed_at?->copy()->addMonthsNoOverflow($subscription->months),
            default => null,
        };
        $subscription->forceFill([
            'status' => BillingSubscription::CANCELLED, 'cancel_mode' => $mode, 'cancel_reason' => $reason, 'cancelled_at' => now(), 'retrying' => false,
            'ends_at' => $until !== null && $until->isFuture() ? $until : now(),
        ])->save();
        if ($mode !== BillingSubscription::END_PLAN) {
            return;
        }
        // Deja el plan sin haber pagado este periodo: esa factura no se le cobra.
        BillingInvoice::query()->where('subscription_id', $subscription->id)->whereIn('status', BillingInvoice::OPEN)->get()
            ->each(fn (BillingInvoice $invoice) => $this->invoices->void($invoice));
        if (! $subscription->ends_at?->isFuture()) {
            $this->endPlan($subscription);
        }
    }
}
