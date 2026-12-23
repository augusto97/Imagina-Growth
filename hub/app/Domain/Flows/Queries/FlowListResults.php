<?php

declare(strict_types=1);

namespace App\Domain\Flows\Queries;

use App\Analytics\Semantic\HistoryStart;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Messaging\Queries\ReplySales;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El resultado de cada automatización para la lista (Mensajes → Automatizaciones): el dinero que generó este mes según
 * MoneyGenerated (la única consulta del dinero generado: cada venta una sola vez), cuántos lograron la meta este mes
 * (compraron, agendaron, avanzaron…: lo que importa en un negocio sin tienda), cuántos mensajes salieron y la
 * comparación con el grupo de control de los últimos 90 días (los que no recibieron mensajes). En pocas consultas para
 * todos los flujos; el dinero va en caché con la versión de la ingesta.
 *
 * Desde la 0.28.0 (revisión de módulos M6) también quiénes respondieron en su chat y lo que se vendió después ahí
 * (ReplySales), por flujo y en el total del mes, que es el del módulo de MoneyGenerated (el de Resultados).
 *
 * Desde la 0.34.0 (revisión de módulos M8) el recorrido del mes en tres cifras, «entraron → recibieron → compraron»:
 * `entered` (personas que entraron este mes, sin el grupo de control ni las pruebas), `received` (personas a las que les
 * llegó al menos un mensaje de la automatización este mes: enviado, entregado o leído) y `converted` (personas que lograron
 * la meta este mes). Las tres cuentan personas, no entradas: quien entra dos veces cuenta una.
 *
 * Desde la 0.61.0 (rediseño de Automatizaciones), cifras con contexto: `daily` en cada flujo (personas que entraron cada
 * día de los últimos 30, en la zona del espacio de trabajo, para la minigráfica de la fila) y, en el total, lo mismo de
 * todas (`daily`), las metas, los mensajes y las entradas del mes, y `previous`: el mismo tramo del mes anterior
 * (`MoneyGenerated::sameStretchLastMonth`) para comparar el dinero, las metas, los mensajes y las entradas.
 *
 * La meta también cuenta si llega en los días de la atribución después de terminar el recorrido (0.76.0, `FlowSignals`), y
 * el total de metas del mes son personas distintas, como el de entradas.
 */
final class FlowListResults
{
    /** Días hacia atrás para comparar con el grupo de control. */
    public const CONTROL_DAYS = 90;

    /** Contactos por grupo para decir algo del grupo de control (como el incremento de FlowAnalytics). */
    public const MIN_GROUP = 30;

    /** Días de la minigráfica de cada fila (personas que entraron por día). */
    public const TREND_DAYS = 30;

    public function __construct(private readonly MoneyGenerated $money, private readonly ReplySales $replies) {}

    /**
     * @param  list<string>  $flowIds  IDs internos
     * @return array{month: array{from: string, to: string}, flows: array<string, array{revenue: string, orders: int, conversions: int, messages: int, entered: int, received: int, converted: int,
     *     replied: int, chat_sales: array{revenue: string, orders: int},
     *     control: array{treatment_n: int, treatment_converted: int, holdout_n: int, holdout_converted: int, enough: bool, difference: float|null},
     *     daily: list<int>}>,
     *     totals: array{revenue: string, orders: int, replied: int, chat_sales: array{revenue: string, orders: int}, conversions: int, messages: int, entered: int, daily: list<int>,
     *     previous: array{revenue: string, orders: int, conversions: int, messages: int, entered: int}|null}, window_days: int}
     */
    public function handle(Workspace $workspace, array $flowIds, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        [$from, $to] = MoneyGenerated::month($workspace, $now);
        // El total del mes es el del módulo de automatizaciones de MoneyGenerated (el mismo número de Resultados, también
        // con las archivadas) y las respuestas de todos los mensajes de automatizaciones que salieron en el mes (M6).
        /** @var array{flows: array<string, array{revenue: string, orders: int}>, module: array{revenue: string, orders: int}} $bySource */
        $bySource = MetricQueryRunner::remember($workspace, 'flows:money2:'.$from->toDateString(), function () use ($workspace, $from, $to): array {
            $all = $this->money->bySource($workspace, $from, $to);

            return ['flows' => $all['flows'], 'module' => $all['modules']['flows'] ?? ['revenue' => '0.00', 'orders' => 0]];
        });
        $allIds = array_values(array_map(strval(...), DB::table('flows')->where('workspace_id', $workspace->id)->pluck('id')->all()));
        /** @var array{window_days: int, sources: array<string, array{replied: int, chat_sales: array{revenue: string, orders: int}}>, total: array{replied: int, chat_sales: array{revenue: string, orders: int}}} $replies */
        $replies = MetricQueryRunner::remember($workspace, 'flows:replies:'.$from->toDateString(), fn () => $this->replies->handle($workspace, 'flow', $allIds, $from, $to));
        [$prevFrom, $prevTo] = MoneyGenerated::sameStretchLastMonth($workspace, $now);
        /** @var array{revenue: string, orders: int} $prevMoney */
        $prevMoney = MetricQueryRunner::remember($workspace, 'flows:money-prev:'.$prevFrom->toDateString().':'.$prevTo->format('YmdH'), function () use ($workspace, $prevFrom, $prevTo): array {
            return $this->money->bySource($workspace, $prevFrom, $prevTo)['modules']['flows'] ?? ['revenue' => '0.00', 'orders' => 0];
        });
        $zero = ['conversions' => 0, 'messages' => 0, 'entered' => 0];
        // Null si el negocio casi no existía en ese tramo (0.84.0): un porcentaje contra eso no dice nada.
        $previous = HistoryStart::covers(HistoryStart::of($workspace), $prevFrom, $prevTo)
            ? ['revenue' => (string) $prevMoney['revenue'], 'orders' => (int) $prevMoney['orders']] + $zero : null;
        $out = ['month' => ['from' => $from->toDateString(), 'to' => $to->subDay()->toDateString()], 'flows' => [],
            'totals' => $bySource['module'] + $replies['total'] + $zero + ['daily' => array_fill(0, self::TREND_DAYS, 0),
                'previous' => $previous],
            'window_days' => $replies['window_days']];
        if ($flowIds === []) {
            return $out;
        }
        $ws = $workspace->id;
        $range = [$from->utc(), $to->utc()];
        $money = $bySource['flows'];
        $goals = DB::table('flow_runs')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('exit_reason', 'goal_reached')->where('is_holdout', false)
            ->whereBetween('ended_at', $range)->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->groupBy('flow_id')->selectRaw('flow_id, COUNT(*) AS n, COUNT(DISTINCT contact_id) AS people')->get()->keyBy('flow_id')->all();
        $sent = DB::table('messages')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('direction', 'out')
            ->whereBetween('created_at', $range)->whereNotIn('status', ['denied', 'skipped', 'deferred'])
            ->groupBy('flow_id')->selectRaw('flow_id, COUNT(*) AS n')->pluck('n', 'flow_id')->all();
        $entered = DB::table('flow_runs')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('is_holdout', false)
            ->whereBetween('started_at', $range)->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->groupBy('flow_id')->selectRaw('flow_id, COUNT(DISTINCT contact_id) AS n')->pluck('n', 'flow_id')->all();
        // Le llegó: el proveedor lo aceptó (o confirmó la entrega o la lectura); lo frenado, aplazado o fallido no cuenta.
        $received = DB::table('messages')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('direction', 'out')
            ->whereBetween('created_at', $range)->whereNotNull('contact_id')
            ->where(fn ($q) => $q->whereNotNull('sent_at')->orWhereIn('status', ['sent', 'delivered', 'read']))
            ->groupBy('flow_id')->selectRaw('flow_id, COUNT(DISTINCT contact_id) AS n')->pluck('n', 'flow_id')->all();
        $groups = DB::table('flow_runs')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)
            ->where('started_at', '>=', $now->subDays(self::CONTROL_DAYS)->utc())
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->groupBy('flow_id', 'is_holdout')
            ->selectRaw("flow_id, is_holdout, COUNT(*) AS n, SUM(exit_reason = 'goal_reached') AS converted")->get();
        // El mismo tramo del mes anterior, para comparar (metas sin el grupo de control, mensajes y personas que entraron).
        if ($previous !== null) {
            $prevRange = [$prevFrom->utc(), $prevTo->utc()];
            $previous['conversions'] = (int) DB::table('flow_runs')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('exit_reason', 'goal_reached')
                ->where('is_holdout', false)->whereBetween('ended_at', $prevRange)->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))->distinct()->count('contact_id');
            $previous['messages'] = (int) DB::table('messages')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('direction', 'out')
                ->whereBetween('created_at', $prevRange)->whereNotIn('status', ['denied', 'skipped', 'deferred'])->count();
            $previous['entered'] = (int) DB::table('flow_runs')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('is_holdout', false)
                ->whereBetween('started_at', $prevRange)->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))->distinct()->count('contact_id');
            $out['totals']['previous'] = $previous;
        }
        $daily = $this->daily($workspace, $flowIds, $now);
        $control = [];
        foreach ($groups as $row) {
            $side = (int) $row->is_holdout === 1 ? 'holdout' : 'treatment';
            $control[(string) $row->flow_id][$side] = ['n' => (int) $row->n, 'converted' => (int) $row->converted];
        }

        foreach ($flowIds as $id) {
            $t = $control[$id]['treatment'] ?? ['n' => 0, 'converted' => 0];
            $h = $control[$id]['holdout'] ?? ['n' => 0, 'converted' => 0];
            $enough = $t['n'] >= self::MIN_GROUP && $h['n'] >= self::MIN_GROUP;
            $out['flows'][$id] = [
                'revenue' => $money[$id]['revenue'] ?? '0.00',
                'orders' => $money[$id]['orders'] ?? 0,
                'conversions' => (int) ($goals[$id]->n ?? 0),
                'messages' => (int) ($sent[$id] ?? 0),
                'entered' => (int) ($entered[$id] ?? 0),
                'received' => (int) ($received[$id] ?? 0),
                'converted' => (int) ($goals[$id]->people ?? 0),
                'replied' => $replies['sources'][$id]['replied'] ?? 0,
                'chat_sales' => $replies['sources'][$id]['chat_sales'] ?? ['revenue' => '0.00', 'orders' => 0],
                'control' => [
                    'treatment_n' => $t['n'], 'treatment_converted' => $t['converted'],
                    'holdout_n' => $h['n'], 'holdout_converted' => $h['converted'],
                    'enough' => $enough,
                    // Diferencia de tasas (puntos porcentuales como fracción): expuestos − control.
                    'difference' => $enough ? round($t['converted'] / $t['n'] - $h['converted'] / $h['n'], 4) : null,
                ],
                'daily' => $daily[$id] ?? array_fill(0, self::TREND_DAYS, 0),
            ];
            $out['totals']['messages'] += $out['flows'][$id]['messages'];
            $out['totals']['daily'] = array_map(fn (int $sum, int $n): int => $sum + $n, $out['totals']['daily'], $out['flows'][$id]['daily']);
        }
        // Personas, no metas (0.76.0): una compra dentro de los días de medición de dos automatizaciones es una sola persona.
        $out['totals']['conversions'] = (int) DB::table('flow_runs')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('exit_reason', 'goal_reached')
            ->where('is_holdout', false)->whereBetween('ended_at', $range)->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))->distinct()->count('contact_id');
        $out['totals']['entered'] = (int) DB::table('flow_runs')->where('workspace_id', $ws)->whereIn('flow_id', $flowIds)->where('is_holdout', false)
            ->whereBetween('started_at', $range)->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))->distinct()->count('contact_id');

        return $out;
    }

    /**
     * Personas que entraron a cada flujo por día en los últimos `TREND_DAYS` días (hoy incluido, en la zona del espacio de
     * trabajo), sin el grupo de control ni las pruebas. La posición 0 es el día más antiguo.
     *
     * @param  list<string>  $flowIds
     * @return array<string, list<int>>
     */
    private function daily(Workspace $workspace, array $flowIds, CarbonImmutable $now): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $today = $now->setTimezone($tz)->startOfDay();
        $first = $today->subDays(self::TREND_DAYS - 1);
        $offset = $now->setTimezone($tz)->format('P');
        $rows = DB::table('flow_runs')->where('workspace_id', $workspace->id)->whereIn('flow_id', $flowIds)->where('is_holdout', false)
            ->whereBetween('started_at', [$first->utc(), $today->addDay()->utc()])
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->groupBy('flow_id', 'day')
            ->selectRaw("flow_id, DATE(CONVERT_TZ(started_at, '+00:00', ?)) AS day, COUNT(DISTINCT contact_id) AS n", [$offset])->get();
        $out = [];
        foreach ($rows as $row) {
            $index = (int) $first->diffInDays(CarbonImmutable::parse((string) $row->day, $tz), false);
            if ($index < 0 || $index >= self::TREND_DAYS) {
                continue;
            }
            $out[(string) $row->flow_id] ??= array_fill(0, self::TREND_DAYS, 0);
            $out[(string) $row->flow_id][$index] = (int) $row->n;
        }

        return $out;
    }
}
