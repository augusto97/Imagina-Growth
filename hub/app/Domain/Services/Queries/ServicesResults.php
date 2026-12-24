<?php

declare(strict_types=1);

namespace App\Domain\Services\Queries;

use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Models\Flow;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Queries\LeadKpis;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Resultados de un negocio sin tienda (rediseño v2 §11.2, modulos.md M18 «Resultados de servicios») para un periodo:
 *
 * - `kpis`: los del Inicio (ServicesKpis) frente al periodo anterior.
 * - `leads`: de LeadKpis (el embudo del pipeline principal, leads por fuente con sus ganados y su valor, primera
 *   respuesta) y los leads por origen y por día o semana.
 * - `appointments`: agendadas en el periodo; de las citas del periodo (por su hora), cumplidas, no asistidas,
 *   canceladas y pendientes, la tasa de asistencia (cumplidas ÷ cumplidas + no asistidas) y las próximas desde hoy.
 * - `quotes`: cotizaciones enviadas en el periodo: las que se mandan desde el panel o el chat (`sales_quotes`, 0.92.0), las del
 *   cotizador con contacto y las propuestas (un lead que entró a una etapa de cotización); y cuántas se aceptaron, con el valor. Las del
 *   panel tienen su propio sí y su valor; las otras dos se aceptan cuando su lead se gana. Un lead con una cotización mandada cuenta por
 *   ella, no otra vez por su etapa ni por haberse ganado.
 * - `attribution`: el desglose del dinero generado, no otra cuenta (0.76.0): los leads ganados que no son ya un pedido y los
 *   cobros por enlace que no ganaron un lead, una sola vez cada uno y por donde llegó (chat, formulario, anuncio, agenda,
 *   cotizador o cobro por enlace) con la regla de `MoneyGenerated` (`servicesSplit`, 0.84.0): el mismo reparto de «Tu dinero
 *   del mes». Los manuales, los de la API y los paquetes que anotó el equipo son «otros»: la plataforma no los trajo.
 *   `platform_value` es la suma de todo menos «otros»: lo mismo que el dinero generado del Inicio. Aparte, las
 *   automatizaciones y campañas que ayudaron (clic o respuesta en los 5 días antes de ganarse), sin sumar otra vez.
 *
 * Todo sale de MariaDB y siempre filtrado por `workspace_id`.
 */
final class ServicesResults
{
    /** Ventana de atribución de un mensaje con clic o respuesta (días). */
    public const ATTRIBUTION_DAYS = 5;

    public function __construct(private readonly LeadKpis $leadKpis, private readonly MoneyGenerated $money) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, Period $period): array
    {
        $ws = $workspace->id;
        $now = ServicesKpis::measure($ws, $period);
        $before = $period->compare !== null ? ServicesKpis::measure($ws, $period->compare) : [];
        $kpis = [];
        foreach ($now as $name => $value) {
            $previous = $before[$name] ?? null;
            $kpis[$name] = ['value' => $value, 'previous' => $previous, 'change_pct' => $value !== null && $previous !== null && $previous > 0 ? round(($value - $previous) / $previous * 100, 1) : null];
        }
        $pipeline = Pipelines::default($ws);
        $leads = $this->leadKpis->handle($ws, $pipeline, $period->from, $period->to, everyFunnel: true);

        return [
            'period' => $period->toArray(),
            'currency' => (string) ($workspace->currency ?: 'COP'),
            'units' => ServicesKpis::UNITS,
            'kpis' => $kpis,
            'leads' => [
                'total' => $leads['leads'],
                'conversion_rate' => $leads['conversion_rate'],
                'open' => $leads['open'],
                'first_response' => $leads['first_response'],
                'by_source' => $leads['by_source'],
                'by_origin' => ServicesKpis::origins($ws, $period),
                'series' => $this->series($ws, $period),
                'funnel' => ['pipeline' => ['id' => $pipeline->publicId(), 'name' => $pipeline->name], 'stages' => $leads['funnel']],
            ],
            'appointments' => $this->appointments($ws, $period),
            'quotes' => $this->quotes($workspace, $period, $pipeline),
            // De todos los embudos, como «Valor ganado».
            'won' => $this->won($ws, $period),
            'attribution' => $this->attribution($workspace, $period),
        ];
    }

    /** @return array{count: int, value: string} */
    private function won(string $ws, Period $period): array
    {
        return [
            'count' => BroughtLeads::wonHere(DB::table('leads')->where('workspace_id', $ws)->where('won_at', '>=', $period->from->utc())->where('won_at', '<', $period->to->utc()))->count(),
            'value' => number_format((float) LeadMoney::entries($ws, $period->from, $period->to)->sum('money.amount'), 2, '.', ''),
        ];
    }

    /** @return list<array{date: string, leads: int, won: int, won_value: string}> por día, semana o mes según el periodo */
    private function series(string $ws, Period $period): array
    {
        $offset = (int) $period->offsetSeconds();
        // El inicio de cada día, semana (lunes) o mes en la zona del negocio, como Period::buckets().
        [$bucket, $marks] = match ($period->granularity) {
            'week' => ['DATE_SUB(DATE(DATE_ADD(at, INTERVAL ? SECOND)), INTERVAL WEEKDAY(DATE_ADD(at, INTERVAL ? SECOND)) DAY)', 2],
            'month' => ["DATE_FORMAT(DATE_ADD(at, INTERVAL ? SECOND), '%Y-%m-01')", 1],
            default => ['DATE(DATE_ADD(at, INTERVAL ? SECOND))', 1],
        };
        $bindings = array_fill(0, $marks, $offset);
        $range = [$period->from->utc(), $period->to->utc()];
        $leads = fn (string $column): Builder => DB::table('leads')->where('workspace_id', $ws)->where($column, '>=', $range[0])->where($column, '<', $range[1])->select($column.' as at');
        $rows = [];
        foreach (['leads' => BroughtLeads::newHere($leads('created_at')), 'won' => BroughtLeads::wonHere($leads('won_at')), 'won_value' => LeadMoney::entries($ws, $period->from, $period->to)->select(['money.at', 'money.amount'])] as $key => $query) {
            foreach (DB::query()->fromSub($query, 'x')->selectRaw($bucket.' AS d, '.($key === 'won_value' ? 'SUM(amount)' : 'COUNT(*)').' AS v', $bindings)->groupBy('d')->get() as $r) {
                $rows[substr((string) $r->d, 0, 10)][$key] = (float) $r->v;
            }
        }
        $out = [];
        foreach ($period->buckets() as $date) {
            $out[] = ['date' => $date, 'leads' => (int) ($rows[$date]['leads'] ?? 0), 'won' => (int) ($rows[$date]['won'] ?? 0),
                'won_value' => number_format((float) ($rows[$date]['won_value'] ?? 0), 2, '.', '')];
        }

        return $out;
    }

    /** @return array<string, int|float|null> */
    private function appointments(string $ws, Period $period): array
    {
        $row = DB::table('appointments')->where('workspace_id', $ws)->whereBetween('starts_at', [$period->from->utc(), $period->to->utc()])
            ->selectRaw("SUM(status = 'completed') AS completed, SUM(status = 'no_show') AS no_show, SUM(status = 'cancelled') AS cancelled,
                SUM(status IN ('booked', 'confirmed', 'rescheduled')) AS pending, SUM(status = 'confirmed') AS confirmed")->first();
        $completed = (int) ($row->completed ?? 0);
        $noShow = (int) ($row->no_show ?? 0);
        $booked = (int) DB::table('appointments')->where('workspace_id', $ws)->whereBetween('created_at', [$period->from->utc(), $period->to->utc()])->count();

        return [
            'booked' => $booked,
            'completed' => $completed,
            'no_show' => $noShow,
            'cancelled' => (int) ($row->cancelled ?? 0),
            'pending' => (int) ($row->pending ?? 0),
            'confirmed' => (int) ($row->confirmed ?? 0),
            'upcoming' => (int) DB::table('appointments')->where('workspace_id', $ws)->whereIn('status', ['booked', 'confirmed', 'rescheduled'])->where('starts_at', '>=', now())->count(),
            'attendance_rate' => $completed + $noShow > 0 ? round($completed / ($completed + $noShow), 4) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function quotes(Workspace $workspace, Period $period, LeadPipeline $pipeline): array
    {
        $ws = $workspace->id;
        $range = [$period->from->utc(), $period->to->utc()];
        $calculator = DB::table('quotes')->where('workspace_id', $ws)->whereNotNull('contact_id')->whereBetween('created_at', $range);
        $calculatorCount = (int) (clone $calculator)->count();
        $stages = array_values(array_intersect(LeadDefaults::QUOTE_STAGES, array_column($pipeline->stages, 'key'))) ?: LeadDefaults::QUOTE_STAGES;
        // Las que ya se mandaron desde el panel, el chat o el agente, sin las retiradas. El valor, de las que están en la moneda del negocio.
        $sent = DB::table('sales_quotes')->where('workspace_id', $ws)->where('is_template', false)->whereNotNull('sent_at')->where('status', '!=', 'cancelled');
        $made = (clone $sent)->whereBetween('sent_at', $range)->selectRaw("COUNT(*) AS n, COALESCE(SUM(status = 'accepted'), 0) AS yes, COALESCE(SUM(IF(status = 'accepted' AND currency = ?, total, 0)), 0) AS v",
            [strtoupper($workspace->currency ?: 'COP')])->first();
        $proposals = DB::table('lead_activities as la')->join('leads as l', 'l.id', '=', 'la.lead_id')
            ->where('l.workspace_id', $ws)->where('la.workspace_id', $ws)->where('la.kind', 'stage')->whereBetween('la.created_at', $range)
            ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(la.data, '$.to'))"), LeadDefaults::QUOTE_STAGES)
            ->distinct()->pluck('la.lead_id')->map(fn ($v) => (string) $v)->all();
        $leadIds = array_values(array_unique([...array_map('strval', (clone $calculator)->whereNotNull('lead_id')->pluck('lead_id')->all()), ...$proposals]));
        $quoted = $leadIds === [] ? [] : (clone $sent)->whereIn('lead_id', $leadIds)->distinct()->pluck('lead_id')->map(fn ($v) => (string) $v)->all();
        [$proposals, $leadIds] = [array_diff($proposals, $quoted), array_values(array_diff($leadIds, $quoted))];
        // Lo que se acordó, no lo que han pagado: es de cuánto fueron las cotizaciones que aceptaron.
        $accepted = $leadIds === [] ? null : DB::table('leads')->where('workspace_id', $ws)->whereIn('id', $leadIds)->whereNotNull('won_at')
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(value_ws), 0) AS v')->first();
        $madeCount = (int) ($made->n ?? 0);
        $acceptedCount = (int) ($accepted->n ?? 0) + (int) ($made->yes ?? 0);
        $answers = count($leadIds) + $madeCount;

        return [
            'sent' => $calculatorCount + count($proposals) + $madeCount,
            'from_calculator' => $calculatorCount,
            'proposals' => count($proposals),
            'made' => $madeCount,
            'accepted' => $acceptedCount,
            'accepted_value' => number_format((float) ($accepted->v ?? 0) + (float) ($made->v ?? 0), 2, '.', ''),
            'acceptance_rate' => $answers > 0 ? round($acceptedCount / $answers, 4) : null,
            'stages' => $stages,
        ];
    }

    /**
     * De dónde salió lo ganado: el desglose del dinero generado con la regla de `MoneyGenerated` (`servicesSplit`, 0.84.0),
     * el mismo de «Tu dinero del mes» y de la tarjeta de arriba. `flows` y `campaigns` dicen qué mensajes ayudaron (la
     * persona les dio clic o respondió en los 5 días antes de ganarse): no son otra parte de la suma.
     *
     * @return array<string, mixed>
     */
    private function attribution(Workspace $workspace, Period $period): array
    {
        $ws = $workspace->id;
        $split = $this->money->servicesSplit($workspace, $period->from, $period->to);
        $days = self::ATTRIBUTION_DAYS;
        $touch = "SELECT CONCAT(m.source_type, ':', COALESCE(m.flow_id, m.campaign_id, '')) FROM messages m
            WHERE m.workspace_id = leads.workspace_id AND m.contact_id = leads.contact_id AND m.direction = 'out' AND m.source_type IN ('flow', 'campaign')
              AND COALESCE(m.clicked_at, m.replied_at) IS NOT NULL
              AND COALESCE(m.clicked_at, m.replied_at) BETWEEN DATE_SUB(leads.won_at, INTERVAL {$days} DAY) AND leads.won_at
            ORDER BY COALESCE(m.clicked_at, m.replied_at) DESC LIMIT 1";
        // Los que creó una persona o la API no cuentan aquí: la plataforma no los trajo. El que ganó un pago, con lo que pagó en el periodo.
        $rows = LeadMoney::entries($ws, $period->from, $period->to, fn (Builder $q): Builder => $q->whereNull('leads.won_order_id')->whereIn('leads.origin', array_keys(MoneyGenerated::LEAD_ORIGINS)))
            ->selectRaw("SUM(money.amount) AS amount, ({$touch}) AS touch")->groupBy('leads.id', 'leads.workspace_id', 'leads.contact_id', 'leads.won_at')->get();
        $helped = ['flow' => [], 'campaign' => []];
        foreach ($rows as $r) {
            [$kind, $id] = array_pad(is_string($r->touch) ? explode(':', $r->touch, 2) : [], 2, '');
            if (isset($helped[$kind]) && $id !== '') {
                $helped[$kind][$id] = ['count' => ($helped[$kind][$id]['count'] ?? 0) + 1, 'value' => ($helped[$kind][$id]['value'] ?? 0.0) + (float) $r->amount];
            }
        }

        return [
            'window_days' => $days,
            'won' => $split['count'],
            'platform_value' => $split['platform'],
            'groups' => array_map(fn (string $key) => ['key' => $key, 'label' => (string) __('services.attribution.'.$key)] + $split['groups'][$key], MoneyGenerated::SERVICE_GROUPS),
            'flows' => $this->named($ws, 'flows', Flow::ID_PREFIX, $helped['flow']),
            'campaigns' => $this->named($ws, 'campaigns', Campaign::ID_PREFIX, $helped['campaign']),
        ];
    }

    /**
     * @param  array<string, array{count: int, value: float}>  $items
     * @return list<array{id: string, name: string, count: int, value: string}>
     */
    private function named(string $ws, string $table, string $prefix, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $names = DB::table($table)->where('workspace_id', $ws)->whereIn('id', array_keys($items))->pluck('name', 'id');
        uasort($items, fn (array $a, array $b) => $b['value'] <=> $a['value']);
        $out = [];
        foreach ($items as $id => $item) {
            $out[] = ['id' => PrefixedId::encode($prefix, (string) $id), 'name' => (string) ($names[$id] ?? ''), 'count' => $item['count'], 'value' => number_format($item['value'], 2, '.', '')];
        }

        return $out;
    }
}
