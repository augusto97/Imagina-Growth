<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Las reglas de una suscripción (0.74.0, modulos.md M21), antes de que nadie autorice nada:
 *
 * - **Moneda:** la del precio de la cuenta (pesos en Colombia) con Mercado Pago; PayPal no maneja pesos y cobra el precio en
 *   dólares.
 * - **Qué cobra:** el plan por los negocios abiertos hoy y, mes a mes, los clientes adicionales de una agencia. Los que se
 *   abran después y el consumo de IA van en la factura del mes (`InvoiceSuggestion`) hasta que el dueño actualice la suscripción:
 *   la pasarela nunca cobra más de lo que la persona autorizó.
 * - **Cuándo:** ya, o cuando termine lo que ya está cobrado (`PaidPeriod`).
 * - **Subir de plan** rige desde que se autoriza, y la diferencia de los días que quedan se factura aparte. **Bajar** rige
 *   cuando termina lo pagado. Cambiar solo la forma de pago no cambia nada hasta entonces.
 */
final class QuoteSubscription
{
    public function __construct(private readonly BillingGateways $gateways) {}

    /** La moneda y el precio con los que esa pasarela le cobraría el plan a la cuenta. */
    public function price(Account $account, Plan $plan, string $cycle, string $provider): PlanPricing
    {
        $country = $provider === BillingGateway::PAYPAL ? '' : (string) DB::table('accounts')->where('id', $account->id)->value('country');

        return PlanPricing::for($plan, $country, self::openBusinesses($account), $cycle);
    }

    /** ¿Puede cobrarle ese plan a la cuenta? */
    public function available(Account $account, Plan $plan, string $provider): bool
    {
        $price = $this->price($account, $plan, PlanPricing::MONTHLY, $provider);

        return ! $price->free() && $this->gateways->get($provider)->charges($price->currency);
    }

    /** @throws BillingGatewayException */
    public function handle(Account $account, Plan $plan, string $cycle, string $provider, ?CarbonImmutable $now = null): SubscriptionQuote
    {
        $now ??= CarbonImmutable::now();
        $cycle = $cycle === PlanPricing::ANNUAL && PlanPricing::annualDiscountPct() > 0 ? PlanPricing::ANNUAL : PlanPricing::MONTHLY;
        $price = $this->price($account, $plan, $cycle, $provider);
        $gateway = $this->gateways->get($provider);
        if (! $gateway->configured()) {
            throw new BillingGatewayException(__('Ese medio de pago no está disponible.'), 'not_configured');
        }
        if ($price->free()) {
            throw new BillingGatewayException(__('Ese plan no se cobra.'), 'free');
        }
        if (! $gateway->charges($price->currency)) {
            throw new BillingGatewayException(__(':provider no cobra en :currency.', ['provider' => BillingGateways::label($provider), 'currency' => $price->currency]), 'currency');
        }
        [$lines, $amount, $extras] = self::lines($plan, $price);
        $paid = PaidPeriod::for($account, $now);
        $current = ($account->plan_id !== null ? Plan::query()->find($account->plan_id) : null) ?? PlanResolver::defaultPlan();
        [$applyAt, $adjustment] = $this->change($account, $current, $plan, $price, $provider, $paid, $now);

        return new SubscriptionQuote(
            plan: $plan, cycle: $cycle, provider: $provider, currency: $price->currency, amount: $amount,
            months: $cycle === PlanPricing::ANNUAL ? 12 : 1, businesses: $price->businesses, extras: $extras, lines: $lines,
            startAt: $paid['until'] ?? null, applyAt: $applyAt, paidBy: $paid['by'] ?? null, adjustment: $adjustment,
            replaces: BillingSubscription::liveFor($account->id),
        );
    }

    public static function openBusinesses(Account $account): int
    {
        return max(1, DB::table('workspaces')->where('account_id', $account->id)->where('status', '!=', WorkspaceClosure::STATUS)->count());
    }

    /**
     * @param  array{until: CarbonImmutable, by: string}|null  $paid
     * @return array{0: CarbonImmutable|null, 1: string|null}
     */
    private function change(Account $account, ?Plan $current, Plan $plan, PlanPricing $price, string $provider, ?array $paid, CarbonImmutable $now): array
    {
        if ($paid === null || $current === null) {
            return [null, null];
        }
        $until = $paid['until'];
        if ($current->id === $plan->id) {
            return [$until, null];
        }
        $cycle = (string) (DB::table('accounts')->where('id', $account->id)->value('billing_cycle') ?: PlanPricing::MONTHLY);
        $before = $this->price($account, $current, $cycle, $provider);
        // En la moneda de la suscripción nueva; si el plan de antes no tiene precio en ella, no hay con qué comparar.
        $diff = $before->currency === $price->currency ? (float) $price->monthly() - (float) $before->monthly() : 0.0;
        if ($diff <= 0) {
            return [$until, null];
        }
        if ($paid['by'] === 'trial') {
            return [null, null]; // Los días de prueba no se cobran: tampoco la diferencia.
        }
        $amount = round($diff * ($now->diffInSeconds($until) / 86400) / 30, $price->currency === 'COP' ? 0 : 2);

        return [null, $amount > 0 ? Decimal::of($amount) : null];
    }

    /** @return array{0: list<array{concept: string, quantity: int, unit_price: string}>, 1: string, 2: int} */
    private static function lines(Plan $plan, PlanPricing $price): array
    {
        $name = __('Plan :plan', ['plan' => $plan->name]);
        $annual = $price->cycle === PlanPricing::ANNUAL;
        $lines = [[
            'concept' => $annual ? __(':plan, un año', ['plan' => $name]) : $name,
            'quantity' => $price->quantity, 'unit_price' => $annual ? PlanPricing::annual($price->unit) : $price->unit,
        ]];
        $extras = 0;
        // En la anual van en la factura de cada mes: cambian durante el año.
        if (! $annual && $price->extras > 0 && ! Decimal::equals($price->extraUnit, '0')) {
            $extras = $price->extras;
            $lines[] = ['concept' => __('Clientes adicionales'), 'quantity' => $extras, 'unit_price' => $price->extraUnit];
        }
        $amount = array_reduce($lines, fn (string $sum, array $l) => Decimal::add($sum, Decimal::mul($l['unit_price'], (string) $l['quantity'])), '0.00');

        return [$lines, $amount, $extras];
    }
}
