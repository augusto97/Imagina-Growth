<?php

declare(strict_types=1);

namespace App\Analytics\Dashboards;

use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\Period;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * 12. «¿Cómo nos conociste?»: respuestas de la encuesta de la página de gracias
 * frente al canal del último clic del pedido. Muestra lo que la atribución
 * digital no ve: voz a voz, radio, tienda física.
 *
 * Las ventas suman solo los pedidos pagados y la tasa va sobre los pedidos en los que se mostró la encuesta (0.76.0):
 * los que se hicieron en la web desde que existe, pagados o no, porque la página de gracias sale igual con una
 * transferencia o contraentrega pendiente. Los filtros valen igual para las respuestas y para los pedidos.
 */
final class HdyhauDashboard extends Dashboard
{
    /** `created_via` de WooCommerce para lo que se compra en la web (los demás no pasan por la página de gracias). */
    private const CHECKOUTS = ['checkout', 'store-api'];

    public function handle(Workspace $workspace, Period $period, Filters $filters): array
    {
        $responses = DB::table('survey_responses as r')
            ->join('survey_definitions as d', 'd.id', '=', 'r.survey_id')
            ->leftJoin('orders as o', 'o.id', '=', 'r.order_id')
            ->where('r.workspace_id', $workspace->id)->where('d.kind', 'hdyhau')
            ->where('r.created_at', '>=', $period->fromUtc())->where('r.created_at', '<', $period->toUtc());
        $rows = $filters->applyToOrders($responses, $workspace, 'o')
            ->selectRaw("r.answer AS answer, COALESCE(o.channel_last, 'unknown') AS channel, COUNT(*) AS n,
                COALESCE(SUM(CASE WHEN o.is_paid = 1 AND o.status NOT IN ('cancelled', 'failed', 'refunded') THEN o.total_ws END), 0) AS revenue")
            ->groupByRaw("r.answer, COALESCE(o.channel_last, 'unknown')")
            ->get();

        $answers = [];
        $matrix = [];
        $total = 0;
        foreach ($rows as $r) {
            $answer = (string) ($r->answer ?? 'otro');
            $answers[$answer]['responses'] = ($answers[$answer]['responses'] ?? 0) + (int) $r->n;
            $answers[$answer]['revenue'] = ($answers[$answer]['revenue'] ?? 0) + (float) $r->revenue;
            $matrix[] = ['answer' => $answer, 'channel' => (string) $r->channel, 'responses' => (int) $r->n];
            $total += (int) $r->n;
        }
        $list = [];
        foreach ($answers as $answer => $a) {
            $list[] = ['answer' => $answer, 'responses' => $a['responses'], 'share' => self::ratio($a['responses'], $total), 'revenue' => round($a['revenue'], 2)];
        }
        usort($list, fn ($a, $b) => $b['responses'] <=> $a['responses']);

        return ['responses' => $total, 'response_rate' => $this->responseRate($workspace, $period, $filters), 'answers' => $list, 'matrix' => $matrix];
    }

    /** De los pedidos del periodo en los que se mostró la encuesta, cuántos la respondieron (nunca más de 1; null sin pedidos). */
    private function responseRate(Workspace $workspace, Period $period, Filters $filters): ?float
    {
        $survey = DB::table('survey_definitions')->where('workspace_id', $workspace->id)->where('kind', 'hdyhau')->first(['id', 'created_at']);
        if ($survey === null) {
            return null;
        }
        $answered = fn ($q) => $q->selectRaw('1')->from('survey_responses as r')->where('r.workspace_id', $workspace->id)
            ->where('r.survey_id', $survey->id)->whereColumn('r.order_id', 'orders.id');
        // Los de antes de la encuesta (el historial importado) no la vieron; quien respondió la vio seguro.
        $shown = $this->orders($workspace, $period, $filters)->where(fn ($q) => $q->whereExists($answered)
            ->orWhere(fn ($w) => $w->where('orders.created_at', '>=', $survey->created_at)
                ->where(fn ($v) => $v->whereIn('orders.created_via', self::CHECKOUTS)->orWhereNull('orders.created_via'))));
        $orders = (clone $shown)->count();

        return $orders > 0 ? self::ratio($shown->whereExists($answered)->count(), $orders) : null;
    }
}
