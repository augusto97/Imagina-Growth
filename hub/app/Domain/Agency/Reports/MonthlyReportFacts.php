<?php

declare(strict_types=1);

namespace App\Domain\Agency\Reports;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Billing\Queries\PlatformReturn;
use App\Domain\Intelligence\Insights\Queries\TopInsights;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los hechos del reporte mensual (M22): el dinero generado por módulo, los KPI
 * del mes contra el anterior, los hallazgos principales y lo que dicen las
 * predicciones. Son los únicos números que puede citar el resumen con IA.
 * Sin datos personales: todo son agregados.
 *
 * `modo`: «tienda» si el espacio de trabajo tiene un sitio WooCommerce o pedidos; si no,
 * «servicios» (sitio corporativo): las ventas son los leads ganados, se habla de
 * negocios cerrados en lugar de pedidos y no van los indicadores de pedidos ni las
 * predicciones de recompra, que no aplican.
 *
 * `conversaciones` (0.29.0, R3): la métrica que guía, lo vendido desde los chats (la IA y el equipo), los chats, los que
 * atendió y resolvió sola la IA y el tiempo ahorrado, con el mes anterior (`ChatResults`, las cifras del Inicio). No va
 * si el negocio no tiene chats.
 *
 * `retorno` (0.29.0, A5): lo generado frente al precio del plan y las veces que lo devolvió, con el mes anterior
 * (`PlatformReturn`, la misma cuenta de «Plan y facturación»). Sin precio (plan gratuito o de la plataforma) va lo
 * generado sin las veces; sin nada generado ni precio, no va.
 */
final class MonthlyReportFacts
{
    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly ChatResults $chats,
        private readonly PlatformReturn $return,
    ) {}

    /** @return array<string, string> */
    public static function moduleLabels(): array
    {
        return [
            'affiliates' => __('Afiliados'),
            'referrals' => __('Referidos'),
            'flows' => __('Automatizaciones'),
            'campaigns' => __('Campañas'),
            'ai_agent' => __('Agente de ventas con IA'),
            'inbox' => __('Bandeja de conversaciones'),
            'widgets' => __('Captación en el sitio'),
            'recovered_carts' => __('Carritos recuperados'),
            'messages' => __('Otros mensajes'),
            'recommendations' => __('Recomendaciones en tu web'),
            'banners' => __('Banners en tu web'),
            'leads' => __('Leads ganados'),
            'bookings' => __('Citas agendadas'),
            'quotes' => __('Cotizador'),
        ];
    }

    /**
     * @param  CarbonImmutable  $period  cualquier día del mes del reporte (en la zona del espacio de trabajo)
     * @return array<string, mixed>
     */
    public function build(Workspace $workspace, CarbonImmutable $period): array
    {
        [$from, $to] = MoneyGenerated::month($workspace, $period);
        [$prevFrom, $prevTo] = [$from->subMonth(), $from];
        $money = $this->money->forWorkspace($workspace, $from, $to);
        $previous = $this->money->forWorkspace($workspace, $prevFrom, $prevTo);
        $labels = self::moduleLabels();

        $mode = self::mode($workspace);
        $kpis = [];
        $now = $this->kpis($workspace, $from, $to, $mode);
        $before = $this->kpis($workspace, $prevFrom, $prevTo, $mode);
        foreach ($now as $key => $kpi) {
            if ($mode === 'tienda' && ($key === 'leads_nuevos' || $key === 'leads_ganados')) {
                if ((float) $kpi['valor'] === 0.0 && (float) $before[$key]['valor'] === 0.0) {
                    continue; // no usa leads
                }
            }
            $kpis[] = $kpi + ['clave' => $key, 'anterior' => $before[$key]['valor'], 'cambio_pct' => self::change((float) $kpi['valor'], (float) $before[$key]['valor'])];
        }

        $modules = [];
        foreach ($money['modules'] as $m) {
            if ((float) $m['revenue'] <= 0 && $m['orders'] === 0) {
                continue;
            }
            $modules[] = ['clave' => $m['key'], 'modulo' => $labels[$m['key']] ?? $m['key'], 'ventas' => self::round($m['revenue']), 'pedidos' => $m['orders'],
                'participacion_pct' => (float) $money['total'] > 0 ? round((float) $m['revenue'] / (float) $money['total'] * 100, 1) : 0.0];
        }

        $insights = array_map(fn (array $i): array => [
            'titulo' => (string) $i['title'],
            'severidad' => (string) $i['severity'],
            'impacto' => $i['impact'] === null ? null : self::round((string) $i['impact']),
        ], TopInsights::facts($workspace, 3));

        return [
            'negocio' => $workspace->name,
            'modo' => $mode,
            'mes' => self::monthName($from),
            'periodo' => ['desde' => $from->toDateString(), 'hasta' => $to->subDay()->toDateString(), 'mes' => $from->format('Y-m')],
            'moneda' => $money['currency'],
            'dinero_generado' => [
                'total' => self::round($money['total']),
                'pedidos' => $money['orders'],
                'ventas_tienda' => self::round($money['store_total']),
                'participacion_pct' => $money['share_pct'],
                'mes_anterior' => self::round($previous['total']),
                'cambio_vs_anterior_pct' => self::change((float) $money['total'], (float) $previous['total']),
                'por_modulo' => $modules,
            ],
            'kpis' => $kpis,
            'hallazgos' => $insights,
            'predicciones' => $this->predictions($workspace),
        ] + array_filter([
            'conversaciones' => $this->conversations($workspace, $from, $to, $prevFrom, $prevTo),
            'retorno' => $this->platformReturn($workspace, $money, $previous),
        ]);
    }

    /**
     * Lo de los chats del mes frente al anterior, con las claves que lee el resumen. Null sin chats.
     *
     * @return array<string, mixed>|null
     */
    private function conversations(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom, CarbonImmutable $prevTo): ?array
    {
        $c = $this->chats->compare($workspace, $from, $to, $prevFrom, $prevTo);

        return $c === null ? null : ['mes' => $c['actual'], 'mes_anterior' => $c['anterior'], 'cambio_vendido_pct' => $c['cambio_vendido_pct']];
    }

    /**
     * Lo que devolvió la plataforma frente al precio del plan, con las claves que lee el resumen. Null sin nada generado
     * ni precio.
     *
     * @param  array{currency: string, from: string, to: string, total: string, orders: int, modules: list<array{key: string, revenue: string, orders: int}>}  $money
     * @param  array{currency: string, from: string, to: string, total: string, orders: int, modules: list<array{key: string, revenue: string, orders: int}>}  $previous
     * @return array<string, mixed>|null
     */
    private function platformReturn(Workspace $workspace, array $money, array $previous): ?array
    {
        $r = $this->return->fromMoney($workspace, $money, $previous);
        if ($r['price'] === null && $r['current']['generated'] <= 0) {
            return null;
        }

        return [
            'generado' => $r['current']['generated'],
            'precio_plan' => $r['price'],
            'plan' => $r['plan']['name'] ?? null,
            'veces' => $r['current']['ratio'],
            'mes_anterior' => ['generado' => $r['previous']['generated'], 'veces' => $r['previous']['ratio']],
            'sin_precio' => $r['reason'],
        ];
    }

    /** «tienda» con un sitio WooCommerce o algún pedido; si no, «servicios» (sitio corporativo). */
    public static function mode(Workspace $workspace): string
    {
        $store = DB::table('sites')->where('workspace_id', $workspace->id)->where('platform', 'woocommerce')->exists()
            || DB::table('orders')->where('workspace_id', $workspace->id)->exists();

        return $store ? 'tienda' : 'servicios';
    }

    /** @return array<string, array{nombre: string, valor: float|int, unidad: string}> */
    private function kpis(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, string $mode = 'tienda'): array
    {
        if ($mode === 'servicios') {
            $won = DB::table('leads')->where('workspace_id', $workspace->id)->where('stage', 'won')
                ->where('won_at', '>=', $from->utc())->where('won_at', '<', $to->utc())
                ->selectRaw('COUNT(*) AS n, COALESCE(SUM(value_ws), 0) AS revenue')->first();
            $n = (int) ($won->n ?? 0);
            $revenue = (float) ($won->revenue ?? 0);
            $new = DB::table('leads')->where('workspace_id', $workspace->id)->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc())->count();

            return [
                'ventas' => ['nombre' => __('Ventas (leads ganados)'), 'valor' => round($revenue, 0), 'unidad' => 'money'],
                'leads_nuevos' => ['nombre' => __('Leads nuevos'), 'valor' => $new, 'unidad' => 'count'],
                'leads_ganados' => ['nombre' => __('Negocios cerrados'), 'valor' => $n, 'unidad' => 'count'],
                'ticket_promedio' => ['nombre' => __('Valor promedio por negocio'), 'valor' => $n > 0 ? round($revenue / $n, 0) : 0, 'unidad' => 'money'],
            ];
        }
        $orders = DB::table('orders')->where('workspace_id', $workspace->id)->where('is_paid', true)
            ->whereNotIn('status', ['cancelled', 'failed', 'refunded'])
            ->where('paid_at', '>=', $from->utc())->where('paid_at', '<', $to->utc())
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(total_ws), 0) AS revenue, COUNT(DISTINCT contact_id) AS customers')->first();
        $n = (int) ($orders->n ?? 0);
        $revenue = (float) ($orders->revenue ?? 0);
        $new = DB::table('contacts')->where('workspace_id', $workspace->id)->whereNull('merged_into_id')
            ->where('first_order_at', '>=', $from->utc())->where('first_order_at', '<', $to->utc())->count();
        $leads = ['new' => 0, 'won' => 0];
        if (Schema::hasTable('leads')) {
            $leads['new'] = DB::table('leads')->where('workspace_id', $workspace->id)->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc())->count();
            $leads['won'] = DB::table('leads')->where('workspace_id', $workspace->id)->where('won_at', '>=', $from->utc())->where('won_at', '<', $to->utc())->count();
        }

        return [
            'ventas' => ['nombre' => __('Ventas'), 'valor' => round($revenue, 0), 'unidad' => 'money'],
            'pedidos' => ['nombre' => __('Pedidos'), 'valor' => $n, 'unidad' => 'count'],
            'ticket_promedio' => ['nombre' => __('Ticket promedio'), 'valor' => $n > 0 ? round($revenue / $n, 0) : 0, 'unidad' => 'money'],
            'clientes' => ['nombre' => __('Clientes que compraron'), 'valor' => (int) ($orders->customers ?? 0), 'unidad' => 'count'],
            'clientes_nuevos' => ['nombre' => __('Clientes nuevos'), 'valor' => $new, 'unidad' => 'count'],
            'leads_nuevos' => ['nombre' => __('Leads nuevos'), 'valor' => $leads['new'], 'unidad' => 'count'],
            'leads_ganados' => ['nombre' => __('Leads ganados'), 'valor' => $leads['won'], 'unidad' => 'count'],
        ];
    }

    /**
     * Sin predicciones de valor futuro (todavía no se calculan o no hay compras suficientes) va null, nunca «$0» (E18):
     * el PDF dice «—» con el motivo y el resumen no tiene esa cifra.
     *
     * @return array{clientes_en_riesgo_alto: int, valor_futuro_12m: float|null, compras_esperadas_30_dias: int}
     */
    private function predictions(Workspace $workspace): array
    {
        $base = DB::table('contacts')->where('workspace_id', $workspace->id)->whereNull('merged_into_id');
        $clv = (clone $base)->whereNotNull('predicted_clv_12m_ws');

        return [
            'clientes_en_riesgo_alto' => (clone $base)->where('churn_band', 'high')->count(),
            'valor_futuro_12m' => (clone $clv)->exists() ? round((float) $clv->sum('predicted_clv_12m_ws'), 0) : null,
            'compras_esperadas_30_dias' => (clone $base)->whereBetween('expected_next_order_at', [now(), now()->addDays(30)])->count(),
        ];
    }

    private static function monthName(CarbonImmutable $from): string
    {
        $local = $from->locale('es');

        return $local instanceof CarbonImmutable ? $local->translatedFormat('F \\d\\e Y') : $from->format('Y-m');
    }

    private static function round(string $amount): float
    {
        return round((float) $amount, 0);
    }

    private static function change(float $value, float $base): ?float
    {
        return $base > 0 ? round(($value - $base) / $base * 100, 1) : null;
    }
}
