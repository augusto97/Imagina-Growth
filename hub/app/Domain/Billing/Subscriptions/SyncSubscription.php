<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\GatewayCharge;
use App\Domain\Billing\Gateways\GatewaySubscription;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PlanChangeRequest;
use App\Domain\Billing\Plans\AssignPlan;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Poner una suscripción al día con la pasarela (0.74.0). Es **la** única puerta: el aviso de la pasarela, la vuelta de la
 * persona al panel y la revisión de cada hora solo dicen «mira esta suscripción»; aquí se consulta y se decide. Por eso da
 * igual que un aviso llegue dos veces, tarde o no llegue.
 */
final class SyncSubscription
{
    /** Cuánto hacia atrás se miran los cobros en cada revisión. */
    private const WINDOW_DAYS = 60;

    public function __construct(
        private readonly BillingGateways $gateways, private readonly RecordSubscriptionCharge $record, private readonly EndSubscription $end,
        private readonly AssignPlan $plans, private readonly IssueInvoice $issue, private readonly InvoiceLifecycle $invoices,
        private readonly SubscriptionNotifier $notifier, private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  CarbonImmutable|null  $since  para una devolución de un cobro viejo
     *
     * @throws BillingGatewayException|LockTimeoutException
     */
    public function handle(BillingSubscription $subscription, ?CarbonImmutable $since = null): BillingSubscription
    {
        // Por cuenta: dos suscripciones de la misma (la que entra y la que sale) no se cruzan.
        Cache::lock('igr:billing:subscription:'.$subscription->account_id, 90)->block(20, fn () => $this->sync($subscription->refresh(), $since));

        return $subscription->refresh();
    }

    private function sync(BillingSubscription $subscription, ?CarbonImmutable $since): void
    {
        $gateway = $this->gateways->get($subscription->provider);
        $remote = $gateway->subscription($subscription);
        if ($remote === null) {
            return; // Es de otras llaves (por ejemplo, de cuando estaba en modo de pruebas): el diagnóstico lo avisa.
        }
        if ($subscription->status === BillingSubscription::PENDING) {
            if ($remote->status === GatewaySubscription::PENDING) {
                $subscription->forceFill(['last_synced_at' => now()])->save();

                return;
            }
            if ($remote->status !== GatewaySubscription::ACTIVE) {
                $this->end->expire($subscription);

                return;
            }
            $subscription->forceFill(['next_charge_at' => $remote->nextChargeAt]);
            $this->activate($subscription);
        }

        // Nunca menos que la ventana: sin el cobro que se está reintentando parecería que ya no se reintenta.
        $window = CarbonImmutable::now()->subDays(self::WINDOW_DAYS);
        $from = $since !== null && $since->lessThan($window) ? $since : $window;
        $created = $subscription->created_at?->toImmutable()->subDay();
        $charges = $gateway->subscriptionCharges($subscription, $created !== null && $created->greaterThan($from) ? $created : $from);
        foreach ($charges as $charge) {
            $this->record->handle($subscription, $charge);
        }

        if (! $subscription->live()) {
            // Terminó aquí pero allá sigue viva: la autorizaron tarde o la cancelación no llegó.
            if (in_array($remote->status, [GatewaySubscription::ACTIVE, GatewaySubscription::PAUSED], true)) {
                $this->end->stopProvider($subscription);
            } elseif ($remote->status === GatewaySubscription::ENDED && $subscription->provider_ended_at === null) {
                $subscription->forceFill(['provider_ended_at' => now()])->save();
            }
            $subscription->forceFill(['last_synced_at' => now()])->save();

            return;
        }

        $this->failures($subscription, $remote, $charges);
        $subscription->forceFill(['next_charge_at' => $remote->nextChargeAt ?? $subscription->next_charge_at, 'last_synced_at' => now()])->save();
        if ($remote->status === GatewaySubscription::PAUSED || $remote->status === GatewaySubscription::ENDED) {
            $this->end->system($subscription, 'provider');
        }
    }

    /** Queda activa al final: si algo falla antes, sigue pendiente y la próxima revisión lo hace completo sin repetir nada. */
    private function activate(BillingSubscription $subscription): void
    {
        $account = Account::query()->findOrFail($subscription->account_id);
        $others = BillingSubscription::query()->live()->where('account_id', $account->id)->whereKeyNot($subscription->id)->get();
        foreach ($others as $old) {
            $this->end->system($old, 'replaced', notify: false);
            // La nueva cobra ya: lo que la anterior no pudo cobrar queda dentro de este cobro.
            if ($subscription->start_at === null) {
                BillingInvoice::query()->where('subscription_id', $old->id)->where('source', BillingInvoice::SUBSCRIPTION)->whereIn('status', BillingInvoice::OPEN)->get()
                    ->each(fn (BillingInvoice $invoice) => $this->invoices->void($invoice));
            }
        }
        if ($subscription->applied_at === null && ($subscription->apply_at === null || $subscription->apply_at->isPast())) {
            $this->apply($subscription);
        }
        if ($subscription->adjustment !== null) {
            $this->adjust($account, $subscription);
        }
        $subscription->forceFill(['status' => BillingSubscription::ACTIVE, 'activated_at' => now()])->save();
        PlanChangeRequest::query()->where('account_id', $account->id)->where('status', 'pending')->update(['status' => 'applied', 'handled_at' => now()]);
        $this->audit->handle('billing.subscription_activated', $subscription, [
            'plan' => $subscription->plan_id, 'cycle' => $subscription->cycle, 'provider' => $subscription->provider, 'amount' => $subscription->currency.' '.$subscription->amount,
        ], $subscription->workspace_id, $account->id, $subscription->created_by);
        $this->notifier->activated($subscription);
    }

    /** El plan de la suscripción empieza a regir. También lo llama la revisión de cada hora cuando llega su fecha. */
    public function apply(BillingSubscription $subscription): void
    {
        $account = Account::query()->findOrFail($subscription->account_id);
        $actor = $subscription->created_by !== null ? User::query()->find($subscription->created_by) : null;
        $this->plans->handle($account, $subscription->plan_id, $actor, $subscription->cycle);
        $subscription->forceFill(['applied_at' => now()])->save();
    }

    private function adjust(Account $account, BillingSubscription $subscription): void
    {
        if (BillingInvoice::query()->where('subscription_id', $subscription->id)->where('source', BillingInvoice::ADJUSTMENT)->exists()) {
            return;
        }
        $invoice = $this->issue->handle($account, now()->format('Y-m'), [[
            'concept' => __('Diferencia por subir a :plan hasta el :date', [
                'plan' => $subscription->lines[0]['concept'] ?? $subscription->plan_id,
                'date' => $subscription->start_at?->copy()->settings(['locale' => 'es'])->isoFormat('D [de] MMMM') ?? '',
            ]),
            'quantity' => 1, 'unit_price' => (string) $subscription->adjustment,
        ]], $subscription->currency, origin: ['source' => BillingInvoice::ADJUSTMENT, 'subscription_id' => $subscription->id]);
        if ($this->invoices->send($invoice) === 0) {
            $this->invoices->markSent($invoice);
        }
    }

    /** @param list<GatewayCharge> $charges */
    private function failures(BillingSubscription $subscription, GatewaySubscription $remote, array $charges): void
    {
        $retrying = $remote->retrying;
        foreach ($charges as $charge) {
            $retrying = $retrying || $charge->status === GatewayCharge::RETRYING;
        }
        // PayPal no trae el cobro fallido entre las transacciones: lo dice en la suscripción.
        if ($remote->failedAt !== null && ($subscription->last_charge_at === null || $remote->failedAt->greaterThan($subscription->last_charge_at))) {
            $this->record->failed($subscription, null, $remote->failedAt, $remote->retrying);
        }
        // Solo mientras hay un cobro pendiente: al pagarlo por fuera ya no se reintenta.
        $retrying = $retrying && $subscription->status === BillingSubscription::PAST_DUE;
        if ($subscription->retrying !== $retrying) {
            $subscription->forceFill(['retrying' => $retrying])->save();
        }
    }
}
