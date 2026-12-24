<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanPricing;
use App\Support\Money\Decimal;
use App\Support\Money\ExchangeRates;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lo que le cuesta a la agencia cada cliente en un mes (0.94.0, inteligencia.md §1.9):
 *
 * - **Su plan:** lo que paga al mes por la plataforma, repartido por igual entre los clientes que tiene abiertos. Si paga con suscripción, lo que
 *   dice la suscripción (ahí queda el precio que la plataforma le haya puesto) más los clientes que abrió después; si no, el precio de su plan.
 * - **La IA que usaron:** si el plan la cobra por consumo, lo que gastó cada uno el mes anterior con la clave de la plataforma, que es lo que entra
 *   en la factura de este mes (`InvoiceSuggestion`). Lo que gasta el negocio propio de la agencia no es de ningún cliente.
 *
 * No incluye lo que cobra Meta por los mensajes: eso lo paga cada cliente.
 *
 * @phpstan-type Share array{plan: string, ai: string, total: string}
 */
final class AgencyPlanCost
{
    public function __construct(private readonly ExchangeRates $rates) {}

    /**
     * @param  int  $open  cuántos negocios abiertos tiene la cuenta, con el propio
     * @param  list<string>  $clientIds  los clientes abiertos, en el orden en que llegaron
     * @param  string  $month  AAAA-MM
     * @return array{currency: string, name: string|null, plan: string, ai: string, ai_month: string|null, ai_unknown: bool, total: string, clients: array<string, Share>}
     */
    public function for(string $accountId, int $open, array $clientIds, string $month): array
    {
        [$currency, $monthly, $plan] = $this->plan($accountId, $open);
        $shares = self::split($monthly, count($clientIds));
        [$ai, $unknown] = $plan?->ai_by_consumption === true ? $this->ai($clientIds, $month, $currency) : [[], false];
        $clients = [];
        foreach ($clientIds as $i => $id) {
            $clients[$id] = ['plan' => $shares[$i], 'ai' => $ai[$id] ?? '0.00', 'total' => Decimal::add($shares[$i], $ai[$id] ?? '0')];
        }
        $aiTotal = Decimal::add('0', ...array_values($ai));

        return ['currency' => $currency, 'name' => $plan?->name, 'plan' => $monthly, 'ai' => $aiTotal,
            'ai_month' => $plan?->ai_by_consumption === true ? CarbonImmutable::parse($month.'-01', 'UTC')->subMonth()->format('Y-m') : null,
            'ai_unknown' => $unknown, 'total' => Decimal::add($monthly, $aiTotal), 'clients' => $clients];
    }

    /** @return array{string, string, Plan|null} moneda, lo del mes y el plan */
    private function plan(string $accountId, int $open): array
    {
        $account = DB::table('accounts')->where('id', $accountId)->first(['plan_id', 'country', 'billing_cycle']);
        $country = (string) ($account->country ?? '');
        $plan = isset($account->plan_id) ? Plan::query()->find((string) $account->plan_id) : null;
        $subscription = BillingSubscription::liveFor($accountId);
        if ($plan === null) {
            return $subscription === null ? [$country === 'CO' ? 'COP' : 'USD', '0.00', null] : [(string) $subscription->currency, Decimal::of($subscription->monthly()), null];
        }
        $price = PlanPricing::for($plan, $country, $open, (string) ($account->billing_cycle ?? PlanPricing::MONTHLY));
        if ($subscription === null) {
            return [$price->currency, $price->monthly(), $plan];
        }
        // Los negocios que se abrieron después de suscribirse se facturan aparte.
        $after = $plan->clients_included !== null
            ? Decimal::mul($price->extraUnit, (string) max(0, $price->extras - (int) $subscription->extras))
            : Decimal::mul($price->unit, (string) max(0, $price->businesses - (int) $subscription->businesses));
        $currency = (string) $subscription->currency;

        return [$currency, $currency === $price->currency ? Decimal::add($subscription->monthly(), $after) : Decimal::of($subscription->monthly()), $plan];
    }

    /**
     * @param  list<string>  $clientIds
     * @return array{array<string, string>, bool} lo de cada cliente, y si hubo consumo que no se pudo pasar a esa moneda
     */
    private function ai(array $clientIds, string $month, string $currency): array
    {
        $to = CarbonImmutable::parse($month.'-01', 'UTC');
        $spent = $clientIds === [] ? collect() : DB::table('ai_usage')->whereIn('workspace_id', $clientIds)->where('source', 'platform')
            ->where('date', '>=', $to->subMonth()->toDateString())->where('date', '<', $to->toDateString())
            ->groupBy('workspace_id')->selectRaw('workspace_id, SUM(cost_usd) AS usd')->pluck('usd', 'workspace_id')->filter(fn ($usd): bool => (float) $usd > 0);
        if ($spent->isEmpty()) {
            return [[], false];
        }
        $rate = $this->rates->convert(1.0, 'USD', $currency, $to->subDay()->toDateString()); // la misma tasa de la factura
        if ($rate === null) {
            return [[], true];
        }
        $out = [];
        foreach ($spent as $id => $usd) {
            $out[(string) $id] = Decimal::of(Decimal::mul((string) $usd, Decimal::of($rate, 12), $currency === 'COP' ? 0 : 2));
        }

        return [$out, false];
    }

    /**
     * El total en partes iguales que suman exactamente el total: los centavos que sobran van a los primeros.
     *
     * @return list<string>
     */
    public static function split(string $total, int $parts): array
    {
        if ($parts < 1) {
            return [];
        }
        $base = BigDecimal::of($total)->dividedBy($parts, 2, RoundingMode::Down);
        $cents = BigDecimal::of($total)->minus($base->multipliedBy($parts))->multipliedBy(100)->toScale(0, RoundingMode::HalfUp)->toInt();

        return array_map(fn (int $i): string => (string) ($i < $cents ? $base->plus('0.01') : $base)->toScale(2, RoundingMode::HalfUp), range(0, $parts - 1));
    }
}
