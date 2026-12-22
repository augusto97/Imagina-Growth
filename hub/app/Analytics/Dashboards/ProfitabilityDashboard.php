<?php

declare(strict_types=1);

namespace App\Analytics\Dashboards;

use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\OrderMoney;
use App\Analytics\Semantic\Period;
use App\Domain\Measurement\Queries\AdSpendInCurrency;
use App\Domain\Workspaces\Models\Workspace;

/**
 * 10. Rentabilidad (si hay costos): margen bruto por producto y pedido, MER
 * (ventas ÷ gasto total en anuncios) y ROAS por plataforma con el gasto
 * importado de todo el periodo, en la moneda del negocio (AdSpendInCurrency, 0.75.0).
 */
final class ProfitabilityDashboard extends Dashboard
{
    public function __construct(private readonly AdSpendInCurrency $adSpend) {}

    public function handle(Workspace $workspace, Period $period, Filters $filters): array
    {
        $withCost = (clone $this->paidOrders($workspace, $period, $filters))->whereNotNull('cost_ws')->count();
        $orders = (clone $this->paidOrders($workspace, $period, $filters))->count();
        if ($withCost === 0) {
            return ['available' => false, 'reason' => 'no_costs', 'orders' => $orders];
        }
        $totals = $this->paidOrders($workspace, $period, $filters)->whereNotNull('cost_ws')
            ->selectRaw('COALESCE(SUM(total_ws), 0) AS revenue, COALESCE(SUM(cost_ws), 0) AS cost, COALESCE(SUM('.OrderMoney::sql('shipping').'), 0) AS shipping, COALESCE(SUM('.OrderMoney::sql('tax').'), 0) AS tax, COUNT(*) AS n')
            ->first();
        if ($totals === null) {
            return ['available' => false, 'reason' => 'no_costs', 'orders' => $orders];
        }
        $revenue = (float) $totals->revenue;
        $cost = (float) $totals->cost;
        $netSales = $revenue - (float) $totals->shipping - (float) $totals->tax;

        $stores = $this->stores($workspace);
        $products = $this->paidOrders($workspace, $period, $filters, 'o')->join('order_items as i', 'i.order_id', '=', 'o.id')
            ->whereNotNull('i.cost')
            ->groupBy('o.site_id', 'i.external_product_id')
            ->selectRaw('o.site_id, i.external_product_id AS pid, MAX(i.name) AS name, SUM(i.qty) AS units, SUM('.OrderMoney::sql('i.line_total', 'o').') AS revenue, SUM('.OrderMoney::sql('i.cost * i.qty', 'o').') AS cost')
            ->get()
            ->map(fn ($r) => ['product_id' => (string) $r->pid, 'store' => $stores[$r->site_id] ?? null, 'name' => (string) $r->name, 'units' => round((float) $r->units, 2),
                'revenue' => round((float) $r->revenue, 2), 'cost' => round((float) $r->cost, 2), 'margin' => round((float) $r->revenue - (float) $r->cost, 2),
                'margin_rate' => self::ratio((float) $r->revenue - (float) $r->cost, (float) $r->revenue)])
            ->sortByDesc('margin')->values()->take(50)->all();

        $ads = $this->adSpend->byPlatform($workspace, $period->from->toDateString(), $period->to->subDay()->toDateString());
        $spend = array_map(fn (array $p) => $p['spend'] !== null ? round($p['spend'], 2) : null, $ads['platforms']);
        $ratios = array_filter(array_map(fn (array $p) => $p['ratio'] ? $p['spend'] : null, $ads['platforms']));
        // El total solo se divide si está el gasto de todas las redes: sin una, el retorno saldría más alto.
        $totalSpend = $ads['notes'] === [] && ! $ads['missing_rate'] ? array_sum($spend) : 0;
        $allRevenue = (float) $this->paidOrders($workspace, $period, $filters)->sum('total_ws');

        return [
            'available' => true,
            'coverage' => self::ratio($withCost, $orders),
            'revenue' => round($revenue, 2),
            'cost' => round($cost, 2),
            'gross_margin' => round($netSales - $cost, 2),
            'gross_margin_rate' => self::ratio($netSales - $cost, $netSales),
            'avg_margin_per_order' => round(self::ratio($netSales - $cost, (int) $totals->n, 2), 2),
            'products' => $products,
            'ad_spend' => $spend,
            'mer' => $totalSpend > 0 ? round($allRevenue / $totalSpend, 2) : null,
            'roas_by_platform' => $ratios !== [] ? $this->roas($workspace, $period, $filters, $ratios) : [],
            'ad_spend_state' => ['missing_rate' => $ads['missing_rate'], 'notes' => $ads['notes'], 'fx' => $ads['fx']],
        ];
    }

    /**
     * @param  array<string, float>  $spend
     * @return array<string, float>
     */
    private function roas(Workspace $workspace, Period $period, Filters $filters, array $spend): array
    {
        $orders = $this->paidOrders($workspace, $period, $filters)->selectRaw('contact_id, UNIX_TIMESTAMP(created_at) AS ts, total_ws, channel_last')->get();
        $models = (new Attribution)->loadFor($workspace, $period, $orders)->attribute($orders);
        $map = ['meta' => 'paid_meta', 'google' => 'paid_google', 'tiktok' => 'paid_tiktok'];
        $out = [];
        foreach ($spend as $platform => $amount) {
            $revenue = (float) ($models['last_click'][$map[$platform] ?? $platform]['revenue'] ?? 0);
            $out[$platform] = round($revenue / $amount, 2);
        }

        return $out;
    }
}
