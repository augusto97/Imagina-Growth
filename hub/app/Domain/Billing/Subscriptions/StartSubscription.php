<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El dueño activa el cobro automático (0.74.0): queda una suscripción pendiente y la persona va a Mercado Pago o PayPal a
 * autorizarla. Nada cambia en su plan ni en la suscripción que ya tenga hasta que la pasarela diga que la autorizó
 * (`SyncSubscription`).
 */
final class StartSubscription
{
    public function __construct(
        private readonly QuoteSubscription $quote, private readonly BillingGateways $gateways,
        private readonly EndSubscription $end, private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  string|null  $payerEmail  el correo de la cuenta de Mercado Pago de quien paga (en PayPal no hace falta)
     *
     * @throws BillingGatewayException
     */
    public function handle(Account $account, Workspace $workspace, Plan $plan, string $cycle, string $provider, ?string $payerEmail, User $actor): BillingSubscription
    {
        $quote = $this->quote->handle($account, $plan, $cycle, $provider);
        $gateway = $this->gateways->get($provider);
        $subscription = new BillingSubscription([
            'account_id' => $account->id, 'workspace_id' => $workspace->id, 'provider' => $provider, 'test' => $gateway->test(),
            'status' => BillingSubscription::PENDING, 'plan_id' => $plan->id, 'cycle' => $quote->cycle, 'months' => $quote->months,
            'currency' => $quote->currency, 'amount' => $quote->amount, 'businesses' => $quote->businesses, 'extras' => $quote->extras,
            'lines' => $quote->lines, 'adjustment' => $quote->adjustment, 'payer_email' => $payerEmail, 'start_at' => $quote->startAt,
            'apply_at' => $quote->applyAt, 'replaces_id' => $quote->replaces?->id, 'created_by' => $actor->id,
        ]);
        $subscription->save();
        try {
            $created = $gateway->createSubscription($subscription, BillingUrls::panel($workspace, 'suscripcion='.$subscription->publicId()));
        } catch (BillingGatewayException $e) {
            $subscription->delete();
            throw $e;
        }
        $subscription->forceFill(['external_id' => $created['external_id'], 'external_plan_id' => $created['external_plan_id'], 'approve_url' => $created['url']])->save();

        // Una que quedó a medias ya no sirve: si la autorizan más tarde, se cancela sola (SyncSubscription).
        BillingSubscription::query()->where('account_id', $account->id)->where('status', BillingSubscription::PENDING)->whereKeyNot($subscription->id)->get()
            ->each(fn (BillingSubscription $old) => $this->end->expire($old));
        $this->audit->handle('billing.subscription_started', $subscription, [
            'plan' => $plan->id, 'cycle' => $quote->cycle, 'provider' => $provider, 'amount' => $quote->currency.' '.$quote->amount,
        ], $workspace->id, $account->id, $actor->id);

        return $subscription;
    }
}
