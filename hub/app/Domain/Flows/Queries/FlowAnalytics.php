<?php

declare(strict_types=1);

namespace App\Domain\Flows\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Queries\MessageCosts;
use App\Domain\Messaging\Queries\ReplySales;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Analítica de un flujo (modulos.md M09, «Analítica por nodo»): cuántos entran
 * y salen, conversiones (meta alcanzada), ingresos (de la meta y atribuidos por
 * clic en un mensaje del flujo, con la regla de MoneyGenerated desde la 0.28.0:
 * por la fecha de pago y cada pedido una sola vez, como Resultados), quiénes
 * respondieron en su chat y lo que se vendió después ahí (ReplySales, M6) e
 * incremento frente al grupo de control con su intervalo de confianza del 95%.
 * Sin las pruebas.
 *
 * Costo (F11, estimado): lo que cobra el proveedor por los mensajes del flujo creados en el periodo, en la moneda del
 * espacio de trabajo (MessageCosts), con el retorno (ingresos atribuidos ÷ costo) y el costo por venta. Lo de más de 24
 * meses sale del archivo agregado (`message_archive_daily`).
 */
final class FlowAnalytics
{
    public function __construct(private readonly MessageCosts $costs, private readonly MoneyGenerated $money, private readonly ReplySales $replies) {}

    /** @return array<string, mixed> */
    public function handle(Flow $flow, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $runs = $this->runs($flow, $from, $to);
        $groups = (clone $runs)->selectRaw("
                is_holdout,
                COUNT(*) AS entered,
                SUM(status IN ('active', 'waiting')) AS live,
                SUM(exit_reason = 'goal_reached') AS converted,
                SUM(status IN ('completed', 'exited', 'failed') AND COALESCE(exit_reason, '') NOT IN ('goal_reached', 'filter', 'not_needed')) AS finished,
                SUM(exit_reason = 'filter') AS filtered,
                SUM(exit_reason = 'not_needed') AS not_needed,
                COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(context, '$._goal.revenue_ws')) AS DECIMAL(16,2))), 0) AS revenue
            ")->groupBy('is_holdout')->get()->keyBy(fn ($r) => (int) $r->is_holdout ? 'holdout' : 'treatment');
        $treatment = $this->group($groups->get('treatment'));
        $holdout = $this->group($groups->get('holdout'));

        // Ventas con la regla de MoneyGenerated (la de Resultados, cada pedido una sola vez) y quiénes respondieron en su
        // chat con lo que se vendió después ahí (ReplySales), los dos en el periodo (M6).
        $workspace = Workspace::query()->findOrFail($flow->workspace_id);
        $sold = $this->money->forSources($workspace, 'flows', [(string) $flow->id], $from, $to)[(string) $flow->id] ?? ['revenue' => '0.00', 'orders' => 0];
        $replies = $this->replies->handle($workspace, 'flow', [(string) $flow->id], $from, $to);
        $replied = $replies['sources'][(string) $flow->id] ?? ['replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]];

        $currency = (string) ($workspace->currency ?: 'USD');
        $cost = MessageCosts::merge(
            $this->costs->sum(DB::table('messages as m')->where('m.workspace_id', $flow->workspace_id)->where('m.flow_id', $flow->id)->where('m.direction', 'out')
                ->when($from !== null, fn ($q) => $q->where('m.created_at', '>=', $from))
                ->when($to !== null, fn ($q) => $q->where('m.created_at', '<', $to)), $currency),
            $this->costs->sum(DB::table('message_archive_daily as m')->where('m.workspace_id', $flow->workspace_id)->where('m.flow_id', $flow->id)->where('m.direction', 'out')
                ->when($from, fn ($q, CarbonImmutable $f) => $q->where('m.date', '>=', $f->utc()->toDateString()))
                ->when($to, fn ($q, CarbonImmutable $t) => $q->where('m.date', '<', $t->utc()->toDateString())), $currency, null, true),
        );
        $returns = MessageCosts::returns($cost[''] ?? null, (float) $sold['revenue'], $sold['orders']);

        return [
            'summary' => [
                'entered' => $treatment['entered'] + $holdout['entered'],
                'live' => $treatment['live'] + $holdout['live'],
                // «Cuando algo no pasa» (0.93.0): las que terminaron porque entretanto pasó.
                'not_needed' => $treatment['not_needed'] + $holdout['not_needed'],
                'converted' => $treatment['converted'],
                'conversion_rate' => $treatment['rate'],
                'goal_revenue' => $treatment['revenue'],
                'attributed_orders' => $sold['orders'],
                'attributed_revenue' => $sold['revenue'],
                'replied' => $replied['replied'],
                'chat_sales' => $replied['chat_sales'],
                'window_days' => $replies['window_days'],
                'cost' => $returns['cost'],
                'cost_usd' => $returns['cost_usd'],
                'roi' => $returns['roi'],
                'cost_per_sale' => $returns['cost_per_sale'],
            ],
            'cost_meta' => $this->costs->meta($currency),
            'treatment' => $treatment,
            'holdout' => $holdout,
            'uplift' => $this->uplift($treatment, $holdout),
            'nodes' => $this->nodes($flow, $from, $to),
        ];
    }

    private function runs(Flow $flow, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return DB::table('flow_runs')->where('workspace_id', $flow->workspace_id)->where('flow_id', $flow->id)
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->when($from !== null, fn ($q) => $q->where('started_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('started_at', '<', $to));
    }

    /** @return array{entered: int, live: int, converted: int, finished: int, filtered: int, not_needed: int, rate: float|null, revenue: string, revenue_per_contact: string|null} */
    private function group(?object $row): array
    {
        $entered = (int) ($row->entered ?? 0);
        $filtered = (int) ($row->filtered ?? 0);
        $eligible = $entered - $filtered;
        $converted = (int) ($row->converted ?? 0);
        $revenue = (float) ($row->revenue ?? 0);

        return [
            'entered' => $entered,
            'live' => (int) ($row->live ?? 0),
            'converted' => $converted,
            'finished' => (int) ($row->finished ?? 0),
            'filtered' => $filtered,
            'not_needed' => (int) ($row->not_needed ?? 0),
            'rate' => $eligible > 0 ? round($converted / $eligible, 4) : null,
            'revenue' => number_format($revenue, 2, '.', ''),
            'revenue_per_contact' => $eligible > 0 ? number_format($revenue / $eligible, 2, '.', '') : null,
        ];
    }

    /**
     * Diferencia de tasas de conversión (expuestos − control) con intervalo del
     * 95% por aproximación normal. Sin control o con muestras chicas: null y el motivo.
     *
     * @param  array<string, mixed>  $t
     * @param  array<string, mixed>  $h
     * @return array<string, mixed>
     */
    public function uplift(array $t, array $h): array
    {
        $nt = (int) $t['entered'] - (int) $t['filtered'];
        $nh = (int) $h['entered'] - (int) $h['filtered'];
        if ($nh === 0) {
            return ['available' => false, 'reason' => 'no_holdout'];
        }
        if ($nt < 30 || $nh < 30) {
            return ['available' => false, 'reason' => 'small_sample', 'treatment_n' => $nt, 'holdout_n' => $nh];
        }
        $pt = (int) $t['converted'] / $nt;
        $ph = (int) $h['converted'] / $nh;
        $diff = $pt - $ph;
        $se = sqrt($pt * (1 - $pt) / $nt + $ph * (1 - $ph) / $nh);

        return [
            'available' => true,
            'treatment_rate' => round($pt, 4),
            'holdout_rate' => round($ph, 4),
            'difference' => round($diff, 4),
            'ci_low' => round($diff - 1.96 * $se, 4),
            'ci_high' => round($diff + 1.96 * $se, 4),
            'relative' => $ph > 0 ? round($diff / $ph, 4) : null,
            'significant' => $diff - 1.96 * $se > 0 || $diff + 1.96 * $se < 0,
            'treatment_n' => $nt,
            'holdout_n' => $nh,
        ];
    }

    /**
     * Por ID de nodo, sin el grupo de control (que no envía nada): lo que el
     * flujo hizo con quienes sí lo recorren. El control se compara en `uplift`.
     *
     * @return array<string, array<string, mixed>>
     */
    private function nodes(Flow $flow, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $runIds = $this->runs($flow, $from, $to)->where('is_holdout', false)->select('id');
        $rows = DB::table('flow_run_steps as s')
            ->join('flow_runs as r', 'r.id', '=', 's.run_id')
            ->where('s.workspace_id', $flow->workspace_id)
            ->whereIn('s.run_id', $runIds)
            ->selectRaw("s.node_id, s.outcome, COUNT(DISTINCT s.run_id) AS runs, COUNT(DISTINCT CASE WHEN r.exit_reason = 'goal_reached' THEN s.run_id END) AS converted")
            ->groupBy('s.node_id', 's.outcome')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row->node_id;
            $out[$id] ??= ['reached' => 0, 'outcomes' => [], 'converted' => 0, 'messages' => []];
            $out[$id]['outcomes'][(string) $row->outcome] = (int) $row->runs;
            $out[$id]['reached'] += (int) $row->runs;
            $out[$id]['converted'] += (int) $row->converted;
        }
        // Estado de los mensajes que salieron de cada nodo.
        $messages = DB::table('flow_run_steps as s')
            ->join('messages as m', 'm.id', '=', DB::raw("JSON_UNQUOTE(JSON_EXTRACT(s.details, '$.message_id'))"))
            ->where('s.workspace_id', $flow->workspace_id)->whereIn('s.run_id', $runIds)->where('s.outcome', 'sent')
            ->selectRaw('s.node_id, COUNT(*) AS sent, SUM(m.delivered_at IS NOT NULL) AS delivered, SUM(m.read_at IS NOT NULL OR m.opened_at IS NOT NULL) AS opened, SUM(m.clicked_at IS NOT NULL) AS clicked, SUM(m.status = \'failed\') AS failed')
            ->groupBy('s.node_id')->get();
        foreach ($messages as $row) {
            $id = (string) $row->node_id;
            $out[$id] ??= ['reached' => 0, 'outcomes' => [], 'converted' => 0, 'messages' => []];
            $out[$id]['messages'] = ['sent' => (int) $row->sent, 'delivered' => (int) $row->delivered, 'opened' => (int) $row->opened, 'clicked' => (int) $row->clicked, 'failed' => (int) $row->failed];
        }

        return $out;
    }
}
