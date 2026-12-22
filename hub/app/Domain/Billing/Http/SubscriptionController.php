<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Subscriptions\EndSubscription;
use App\Domain\Billing\Subscriptions\QuoteSubscription;
use App\Domain\Billing\Subscriptions\StartSubscription;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use App\Domain\Billing\Support\AccountBilling;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * El cobro automático del plan en «Plan y facturación» (0.74.0, modulos.md M21): cuánto y cuándo cobraría cada medio de
 * pago, activarlo, volver de la pasarela y cancelarlo. Solo quien maneja la facturación de la cuenta.
 */
final class SubscriptionController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** POST /api/w/{workspace}/billing/subscription/quote {plan_id, cycle}: lo que cobraría cada pasarela por ese plan. */
    public function quote(Request $request, QuoteSubscription $quote, BillingGateways $gateways): JsonResponse
    {
        $account = $this->account();
        [$plan, $cycle] = $this->plan($request, $account);
        $options = [];
        foreach ($gateways->configured() as $gateway) {
            if ($quote->available($account, $plan, $gateway->name())) {
                $options[] = $quote->handle($account, $plan, $cycle, $gateway->name())->toArray() + ['label' => BillingGateways::label($gateway->name()), 'test' => $gateway->test()];
            }
        }

        return response()->json(['options' => $options]);
    }

    /** POST /api/w/{workspace}/billing/subscription {plan_id, cycle, provider, amount, payer_email}: dónde autorizarla. */
    public function store(Request $request, QuoteSubscription $quote, StartSubscription $start): JsonResponse
    {
        $account = $this->account();
        [$plan, $cycle] = $this->plan($request, $account);
        $data = $request->validate([
            'provider' => ['required', Rule::in(BillingGateway::ALL)],
            'amount' => ['required', 'numeric', 'min:0'],
            // Mercado Pago rechaza el cobro si no es el correo de la cuenta de quien paga.
            'payer_email' => ['nullable', 'required_if:provider,'.BillingGateway::MERCADOPAGO, 'email:rfc', 'max:190'],
        ], ['payer_email.required_if' => __('Escribe el correo de tu cuenta de Mercado Pago.')]);
        /** @var User $user */
        $user = $request->user();
        try {
            // El precio que vio: si cambió mientras tanto (abrió otro negocio, otro precio), que lo vuelva a mirar.
            if (! Decimal::equals($quote->handle($account, $plan, $cycle, (string) $data['provider'])->amount, Decimal::of((string) $data['amount']))) {
                return response()->json(['message' => __('El valor cambió. Revísalo y vuelve a intentar.'), 'reason' => 'amount_changed'], 409);
            }
            $subscription = $start->handle(
                $account, $this->current->get(), $plan, $cycle, (string) $data['provider'],
                $data['provider'] === BillingGateway::MERCADOPAGO ? mb_strtolower((string) $data['payer_email']) : null, $user,
            );
        } catch (BillingGatewayException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->reason === 'unreachable' ? 503 : 422);
        }

        return response()->json(['id' => $subscription->publicId(), 'url' => $subscription->approve_url], 201);
    }

    /** POST /api/w/{workspace}/billing/subscription/refresh: al volver de la pasarela. */
    public function refresh(SyncSubscription $sync): JsonResponse
    {
        $account = $this->account();
        $subscription = AccountBilling::subscription($account);
        if ($subscription !== null && ($subscription->live() || $subscription->status === BillingSubscription::PENDING) && Cache::add('igr:billing:subscription-refresh:'.$subscription->id, 1, 5)) {
            try {
                $sync->handle($subscription);
            } catch (BillingGatewayException|LockTimeoutException) {
                // La pasarela no respondió: la pantalla muestra lo que se sabe y la revisión de cada hora sigue.
            }
        }

        return response()->json(['subscription' => AccountBilling::subscription($account)?->toPublicArray()]);
    }

    /** POST /api/w/{workspace}/billing/subscription/cancel {mode: invoices | plan} */
    public function cancel(Request $request, EndSubscription $end): JsonResponse
    {
        $account = $this->account();
        $data = $request->validate(['mode' => ['required', Rule::in([BillingSubscription::TO_INVOICES, BillingSubscription::END_PLAN])]]);
        $subscription = AccountBilling::subscription($account);
        if ($subscription === null || (! $subscription->live() && $subscription->status !== BillingSubscription::PENDING)) {
            return response()->json(['message' => __('No hay un cobro automático activo.')], 422);
        }
        if ($data['mode'] === BillingSubscription::END_PLAN && PlanCatalog::defaultPlanId() === null) {
            return response()->json(['message' => __('Para dejar el plan, escríbenos.')], 422);
        }
        /** @var User $user */
        $user = $request->user();
        try {
            $end->cancel($subscription, $data['mode'], 'owner', $user);
        } catch (BillingGatewayException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 503);
        }

        return response()->json(['subscription' => AccountBilling::subscription($account)?->toPublicArray()]);
    }

    /** @return array{0: Plan, 1: string} */
    private function plan(Request $request, Account $account): array
    {
        $data = $request->validate(['plan_id' => ['required', 'string', 'max:40'], 'cycle' => ['required', Rule::in(PlanPricing::CYCLES)]]);
        // El que ya tiene, aunque sea uno anterior, o uno de los que se ofrecen.
        $plan = $account->plan_id === $data['plan_id'] ? Plan::query()->find($account->plan_id)
            : Plan::query()->offered($account->type === AccountType::Agency)->whereKey((string) $data['plan_id'])->first();
        if ($plan === null) {
            abort(response()->json(['message' => __('Ese plan no existe.')], 422));
        }

        return [$plan, (string) $data['cycle']];
    }

    private function account(): Account
    {
        $account = Account::query()->findOrFail($this->current->get()->account_id);
        abort_unless(AccountBilling::managedByCurrentUser($account), 403);

        return $account;
    }
}
