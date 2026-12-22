<?php

declare(strict_types=1);

namespace App\Domain\Billing\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Lo que te devolvió la plataforma» (0.29.0, A2 y A5): el dinero que generó la plataforma en un mes frente a lo que
 * paga el negocio por su plan, y las veces que lo devolvió (generado ÷ precio), con el mes anterior y el detalle por
 * fuente. Es **la** cuenta del retorno: la usan «Plan y facturación» (`GET billing` → `return`) y el reporte mensual de
 * la agencia (`MonthlyReportFacts` → `retorno`); no la repitas.
 *
 * - El dinero sale de `MoneyGenerated::forWorkspace` (la regla de oro: una sola cifra), en la moneda del espacio de
 *   trabajo; las fuentes son sus módulos con ventas.
 * - El precio es lo que paga al mes cada negocio (`PlanPricing::perBusiness`: en COP si la cuenta factura en COP y el
 *   plan tiene `price_cop`; si no, en USD; en un plan de agencia, la parte de cada cliente), pasado a la moneda del espacio de trabajo con
 *   `ExchangeRates` en el último día del mes. El mes anterior se mide con el plan de hoy (no se guarda el historial).
 * - Sin precio no hay veces: `reason` dice por qué (`no_plan`: sin plan que rija; `free`: plan sin costo, como el
 *   gratuito o el de la plataforma; `no_rate`: sin tasa para cambiar la moneda). Lo generado se muestra igual.
 */
final class PlatformReturn
{
    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly PlanResolver $plans,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * El retorno del mes de `$period` (por defecto el actual, hasta hoy) y del mes anterior completo. `in_progress`
     * dice si el mes aún no termina (entonces `change_pct` es null).
     *
     * @return array<string, mixed>
     */
    public function forMonth(Workspace $workspace, ?CarbonImmutable $period = null): array
    {
        [$from, $to] = MoneyGenerated::month($workspace, $period);
        $result = $this->fromMoney(
            $workspace,
            $this->money->forWorkspace($workspace, $from, $to),
            $this->money->forWorkspace($workspace, $from->subMonth(), $from),
        );
        // Un mes en curso no se compara en porcentaje con uno completo: se muestran los dos, sin el cambio.
        $result['in_progress'] = CarbonImmutable::now()->lessThan($to);
        if ($result['in_progress']) {
            $result['change_pct'] = null;
        }

        return $result;
    }

    /**
     * Con el dinero ya calculado por `MoneyGenerated::forWorkspace` (el reporte mensual lo tiene a la mano).
     *
     * @param  array{currency: string, from: string, to: string, total: string, orders: int, modules: list<array{key: string, revenue: string, orders: int}>}  $money
     * @param  array{currency: string, from: string, to: string, total: string, orders: int, modules: list<array{key: string, revenue: string, orders: int}>}  $previous
     * @return array{currency: string, plan: array{id: string, name: string}|null, price: float|null,
     *     price_source: array{amount: float, currency: string}|null, reason: string|null,
     *     current: array{from: string, to: string, generated: float, orders: int, ratio: float|null, sources: list<array{key: string, revenue: float, orders: int}>},
     *     previous: array{from: string, to: string, generated: float, orders: int, ratio: float|null}, change_pct: float|null}
     */
    public function fromMoney(Workspace $workspace, array $money, array $previous): array
    {
        $currency = $money['currency'];
        $plan = $this->plans->planFor($workspace);
        [$source, $reason] = $this->planPrice($workspace, $plan);
        $price = $source === null ? null : $this->convert($source, $currency, $money['to']);
        $previousPrice = $source === null ? null : $this->convert($source, $currency, $previous['to']);
        if ($source !== null && $price === null) {
            $reason = 'no_rate';
        }

        $generated = round((float) $money['total'], 2);
        $before = round((float) $previous['total'], 2);
        $sources = [];
        foreach ($money['modules'] as $m) {
            if ((float) $m['revenue'] > 0) {
                $sources[] = ['key' => $m['key'], 'revenue' => round((float) $m['revenue'], 2), 'orders' => $m['orders']];
            }
        }

        return [
            'currency' => $currency,
            'plan' => $plan === null ? null : ['id' => (string) $plan->id, 'name' => (string) $plan->name],
            'price' => $price === null ? null : round($price, 0),
            'price_source' => $source,
            'reason' => $reason,
            'current' => ['from' => $money['from'], 'to' => $money['to'], 'generated' => $generated, 'orders' => $money['orders'],
                'ratio' => self::ratio($generated, $price), 'sources' => $sources],
            'previous' => ['from' => $previous['from'], 'to' => $previous['to'], 'generated' => $before, 'orders' => $previous['orders'],
                'ratio' => self::ratio($before, $previousPrice)],
            'change_pct' => $before > 0 ? round(($generated - $before) / $before * 100, 1) : null,
        ];
    }

    /** Veces que devolvió lo que cuesta, con un decimal; null sin precio. */
    public static function ratio(float $generated, ?float $price): ?float
    {
        return $price !== null && $price > 0 ? round($generated / $price, 1) : null;
    }

    /**
     * El precio del plan para este espacio de trabajo en su moneda de factura, o el motivo de no tenerlo.
     *
     * @return array{0: array{amount: float, currency: string}|null, 1: string|null}
     */
    private function planPrice(Workspace $workspace, ?Plan $plan): array
    {
        if ($plan === null) {
            return [null, 'no_plan'];
        }
        if ((string) $plan->id === PlanCatalog::platformPlanId()) {
            return [null, 'free'];
        }
        $account = DB::table('accounts')->where('id', $workspace->account_id)->first(['country', 'billing_cycle']);
        $open = $plan->clients_included === null ? 1 : DB::table('workspaces')->where('account_id', $workspace->account_id)->where('status', '!=', WorkspaceClosure::STATUS)->count();
        $price = PlanPricing::for($plan, (string) ($account->country ?? ''), $open, (string) ($account->billing_cycle ?? PlanPricing::MONTHLY));

        return $price->free() ? [null, 'free'] : [['amount' => (float) $price->perBusiness(), 'currency' => $price->currency], null];
    }

    /** @param array{amount: float, currency: string} $price */
    private function convert(array $price, string $currency, string $date): ?float
    {
        return $this->rates->convert($price['amount'], $price['currency'], $currency, $date);
    }
}
