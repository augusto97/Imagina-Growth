<?php

declare(strict_types=1);

namespace App\Domain\Billing\Invoices;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Subscriptions\SubscriptionCoverage;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Money\Decimal;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Qué se le factura a una cuenta en un mes (M21): lo que propone «Nueva factura», que el superadmin puede editar, y lo que
 * emite el lote del mes. El precio sale de `PlanPricing`.
 *
 * - **Mes a mes:** el plan por cada negocio abierto (los cerrados no se facturan); en un plan de agencia, el plan una vez
 *   y los clientes que pasan de los incluidos.
 * - **Pago anual (0.72.0):** doce meses de una vez con el descuento, y la factura dice cuántos negocios cubre. Mientras
 *   una factura anual que no está anulada cubra el mes, el plan no se vuelve a cobrar; sí los negocios que se abrieron
 *   después y lo que se cobra mes a mes (clientes adicionales de una agencia, IA por consumo).
 * - **Suscripción (0.74.0):** lo que ya cobra Mercado Pago o PayPal no se factura otra vez (`SubscriptionCoverage`). Quedan los
 *   negocios que se abrieron después de suscribirse, la IA por consumo y, si se canceló a mitad del mes, los días que faltan.
 * - **IA por consumo:** lo que gastó cada negocio el mes anterior con la clave de la plataforma (`ai_usage`), al costo.
 *   Lo que usa con su propia clave lo paga él en su proveedor. Sin tasa de cambio guardada la línea no sale
 *   (Plataforma → Instalación avisa).
 *
 * @phpstan-type Line array{concept: string, quantity: int, unit_price: string}
 */
final readonly class InvoiceSuggestion
{
    /** @param list<Line> $lines */
    private function __construct(
        public array $lines,
        public string $currency,
        /** 12 si la factura cubre el año del plan; si no, 1. */
        public int $months,
        /** Cuántos negocios cubre el plan pagado en esta factura. */
        public int $businesses,
        /** El último mes ya pagado con una factura anual (Y-m), si cubre este. */
        public ?string $paidUntil,
        public ?Plan $plan,
        /** El plan lo cobra una suscripción. */
        public bool $subscribed = false,
    ) {}

    /** @param string $period Y-m */
    public static function for(Account $account, string $period): self
    {
        $row = DB::table('accounts')->where('id', $account->id)->first(['plan_id', 'country', 'billing_cycle']);
        $country = (string) ($row->country ?? '');
        $plan = isset($row->plan_id) ? Plan::query()->find((string) $row->plan_id) : null;
        $open = DB::table('workspaces')->where('account_id', $account->id)->where('status', '!=', WorkspaceClosure::STATUS)->count();
        if ($plan === null) {
            return new self([], $country === 'CO' ? 'COP' : 'USD', 1, max(1, $open), null, null);
        }
        $cycle = (string) ($row->billing_cycle ?? PlanPricing::MONTHLY);
        $price = PlanPricing::for($plan, $country, $open, $cycle);
        $paid = self::coverage($account->id, $period);
        $subscription = SubscriptionCoverage::for($account->id, $period);
        $annual = $paid === null && $subscription === null && $price->cycle === PlanPricing::ANNUAL && ! Decimal::equals($price->unit, '0');

        $lines = [];
        $name = __('Plan :plan', ['plan' => $plan->name]);
        if ($annual) {
            $lines[] = self::line(__(':plan, pago anual de :from a :to', ['plan' => $name, 'from' => self::month($period), 'to' => self::month(self::end($period, 12))])
                .(PlanPricing::annualDiscountPct() > 0 ? ' '.__('(:pct % de descuento)', ['pct' => PlanPricing::annualDiscountPct()]) : ''),
                $price->quantity, PlanPricing::annual($price->unit));
        } elseif ($paid === null && $subscription === null) {
            $lines[] = self::line($name, $price->quantity, $price->unit);
        } elseif ($paid === null && $subscription->uncoveredFrom !== null && $price->cycle === PlanPricing::MONTHLY) {
            // Dejó el cobro automático a mitad del mes: solo los días que no alcanzó a pagar.
            $days = Decimal::of(round((float) $price->unit * $subscription->uncovered(), $price->currency === 'COP' ? 0 : 2));
            $lines[] = self::line(__(':plan, del :from al :to', [
                'plan' => $name, 'from' => $subscription->uncoveredFrom->day, 'to' => $subscription->uncoveredFrom->endOfMonth()->settings(['locale' => 'es'])->isoFormat('D [de] MMMM'),
            ]), $price->quantity, $days);
        } elseif ($plan->clients_included === null && $price->businesses > ($paid['businesses'] ?? $subscription->businesses ?? 0)) {
            // Se abrieron después de pagar el año o de suscribirse: van mes a mes hasta la próxima factura anual o hasta que
            // actualice la suscripción.
            $lines[] = self::line(__(':plan, negocios nuevos', ['plan' => $name]), $price->businesses - ($paid['businesses'] ?? $subscription->businesses ?? 0), $price->unit);
        }
        $extras = max(0, $price->extras - ($subscription->extras ?? 0));
        if ($extras > 0 && ! Decimal::equals($price->extraUnit, '0')) {
            $lines[] = self::line(__('Clientes adicionales'), $extras, $price->extraUnit);
        }
        if ($plan->ai_by_consumption) {
            $ai = self::aiConsumption($account->id, $period, $price->currency);
            if ($ai !== null) {
                $lines[] = $ai;
            }
        }

        return new self($lines, $price->currency, $annual ? 12 : 1, $price->businesses, $paid['until'] ?? null, $plan, $subscription !== null);
    }

    /** El total de las líneas. */
    public function total(): string
    {
        return array_reduce($this->lines, fn (string $sum, array $l) => Decimal::add($sum, Decimal::mul($l['unit_price'], (string) $l['quantity'])), '0.00');
    }

    /**
     * La factura anual que cubre ese mes, si hay una sin anular (las de una suscripción anual van por `SubscriptionCoverage`).
     *
     * @return array{until: string, businesses: int}|null
     */
    public static function coverage(string $accountId, string $period): ?array
    {
        $invoice = BillingInvoice::query()->where('account_id', $accountId)->whereNotIn('status', BillingInvoice::CLOSED_UNPAID)->where('source', BillingInvoice::MANUAL)->where('months', '>', 1)
            ->where('period', '<=', $period.'-01')->orderByDesc('period')->first();

        return $invoice === null || $invoice->paidUntil() < $period ? null : ['until' => $invoice->paidUntil(), 'businesses' => max(1, (int) $invoice->businesses)];
    }

    /** @return Line|null */
    private static function aiConsumption(string $accountId, string $period, string $currency): ?array
    {
        $to = self::date($period);
        $from = $to->subMonthNoOverflow();
        $usd = (float) DB::table('ai_usage')->join('workspaces', 'workspaces.id', '=', 'ai_usage.workspace_id')->where('workspaces.account_id', $accountId)
            ->where('ai_usage.source', 'platform')->where('ai_usage.date', '>=', $from->toDateString())->where('ai_usage.date', '<', $to->toDateString())->sum('ai_usage.cost_usd');
        $amount = $currency === 'USD' ? $usd : app(ExchangeRates::class)->convert($usd, 'USD', $currency, $to->subDay()->toDateString());
        $amount = $amount === null ? 0.0 : round($amount, $currency === 'COP' ? 0 : 2);

        return $amount > 0 ? self::line(__('Consumo de inteligencia artificial de :month', ['month' => self::month($from->format('Y-m'))]), 1, Decimal::of($amount)) : null;
    }

    /** @return Line */
    private static function line(string $concept, int $quantity, string $unit): array
    {
        return ['concept' => $concept, 'quantity' => $quantity, 'unit_price' => $unit];
    }

    private static function date(string $period): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period, 'UTC') ?: CarbonImmutable::now('UTC')->startOfMonth();
    }

    /** El último mes que cubre una factura de esos meses. */
    private static function end(string $period, int $months): string
    {
        return self::date($period)->addMonthsNoOverflow($months - 1)->format('Y-m');
    }

    private static function month(string $period): string
    {
        return self::date($period)->settings(['locale' => 'es'])->isoFormat('MMMM [de] YYYY');
    }
}
