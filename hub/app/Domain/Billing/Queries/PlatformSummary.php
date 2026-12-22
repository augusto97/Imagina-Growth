<?php

declare(strict_types=1);

namespace App\Domain\Billing\Queries;

use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resumen del negocio de la plataforma (0.34.0, revisión de módulos A14, modulos.md M21): cuántos clientes hay y en qué
 * estado de cobro, cuántos negocios, lo que se factura al mes según los planes y lo que falta por cobrar.
 *
 * Lo que se factura al mes sale de `PlanPricing` (el mismo precio de las facturas; un pago anual cuenta por su
 * equivalente mensual y la IA por consumo no suma), solo de las cuentas activas o en gracia: las de prueba y las
 * suspendidas no pagan. Todo en consultas agrupadas, nunca una por cuenta.
 */
final class PlatformSummary
{
    /**
     * @return array{
     *     clients: array{total: int, agencies: int, direct: int, new_this_month: int, without_plan: int},
     *     billing: array{trial: int, active: int, grace: int, suspended: int},
     *     workspaces: array{open: int, closed: int},
     *     monthly: list<array{currency: string, amount: string, accounts: int}>,
     *     open_invoices: array{count: int, overdue: int, by_currency: list<array{currency: string, amount: string}>},
     *     paid_this_month: list<array{currency: string, amount: string}>,
     *     month: string
     * }
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $monthStart = $now->startOfMonth();

        $accounts = DB::table('accounts')->get(['id', 'type', 'country', 'plan_id', 'billing_cycle', 'billing_status', 'created_at']);
        $openWorkspaces = DB::table('workspaces')->where('status', '!=', WorkspaceClosure::STATUS)
            ->selectRaw('account_id, COUNT(*) AS n')->groupBy('account_id')->pluck('n', 'account_id');
        $closed = DB::table('workspaces')->where('status', WorkspaceClosure::STATUS)->count();
        $plans = Plan::query()->get()->keyBy('id');
        // Con el cobro automático vale lo que de verdad paga: el precio con el que se suscribió y su moneda (0.74.0).
        $subscriptions = BillingSubscription::query()->live()->orderBy('activated_at')->get()->keyBy('account_id');

        $billing = [BillingStatus::TRIAL => 0, BillingStatus::ACTIVE => 0, BillingStatus::GRACE => 0, BillingStatus::SUSPENDED => 0];
        /** @var array<string, array{amount: string, accounts: int}> $monthly */
        $monthly = [];
        $agencies = 0;
        $new = 0;
        $withoutPlan = 0;
        foreach ($accounts as $account) {
            $status = is_string($account->billing_status) && isset($billing[$account->billing_status]) ? $account->billing_status : BillingStatus::ACTIVE;
            $billing[$status]++;
            $agencies += $account->type === AccountType::Agency->value ? 1 : 0;
            $new += $account->created_at !== null && CarbonImmutable::parse((string) $account->created_at)->greaterThanOrEqualTo($monthStart) ? 1 : 0;
            $plan = $account->plan_id !== null ? $plans->get($account->plan_id) : null;
            if ($plan === null) {
                $withoutPlan++;

                continue;
            }
            if (! in_array($status, [BillingStatus::ACTIVE, BillingStatus::GRACE], true)) {
                continue;
            }
            $price = PlanPricing::for($plan, (string) $account->country, (int) ($openWorkspaces[$account->id] ?? 0), (string) $account->billing_cycle);
            if ($price->free()) {
                continue;
            }
            $subscription = $subscriptions->get((string) $account->id);
            $currency = $subscription !== null ? $subscription->currency : $price->currency;
            $row = $monthly[$currency] ?? ['amount' => '0.00', 'accounts' => 0];
            $monthly[$currency] = ['amount' => Decimal::add($row['amount'], $subscription !== null ? $subscription->monthly() : $price->monthly()), 'accounts' => $row['accounts'] + 1];
        }

        $open = DB::table('billing_invoices')->whereIn('status', ['sent', 'overdue'])
            ->selectRaw("currency, SUM(total) AS amount, COUNT(*) AS n, SUM(status = 'overdue') AS overdue")->groupBy('currency')->orderBy('currency')->get();
        $paid = DB::table('billing_invoices')->where('status', 'paid')->where('paid_at', '>=', $monthStart)
            ->selectRaw('currency, SUM(total) AS amount')->groupBy('currency')->orderBy('currency')->get();

        ksort($monthly);

        return [
            'clients' => [
                'total' => $accounts->count(),
                'agencies' => $agencies,
                'direct' => $accounts->count() - $agencies,
                'new_this_month' => $new,
                'without_plan' => $withoutPlan,
            ],
            'billing' => $billing,
            'workspaces' => ['open' => (int) $openWorkspaces->sum(), 'closed' => $closed],
            'monthly' => array_map(fn (string $currency, array $row) => ['currency' => $currency] + $row, array_keys($monthly), array_values($monthly)),
            'open_invoices' => [
                'count' => (int) $open->sum('n'),
                'overdue' => (int) $open->sum('overdue'),
                'by_currency' => self::amounts($open),
            ],
            'paid_this_month' => self::amounts($paid),
            'month' => $now->format('Y-m'),
        ];
    }

    /**
     * @param  Collection<int, \stdClass>  $rows  filas `{currency, amount}` agrupadas por moneda
     * @return list<array{currency: string, amount: string}>
     */
    private static function amounts(Collection $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['currency' => (string) $row->currency, 'amount' => Decimal::of((string) $row->amount)];
        }

        return $out;
    }
}
