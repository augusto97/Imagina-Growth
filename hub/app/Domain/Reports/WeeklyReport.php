<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Analytics\Semantic\Catalog;
use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Services\Queries\ServicesKpis;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Hechos del resumen semanal al dueño (modulos.md M05): 5 cifras, 3 hallazgos y 1 acción de la última semana completa
 * (lunes a domingo, zona del espacio de trabajo). Las cifras son las del negocio (0.26.1, E18), con la misma regla del
 * Inicio (`StrategyContext::businessType`): una tienda, ventas, pedidos, ticket, clientes nuevos y conversión; un negocio
 * de servicios, personas nuevas, contactos nuevos (leads), citas agendadas, ganados y valor ganado (nunca «Ventas $0,
 * Pedidos 0»); «tienda + servicios», las de la tienda más contactos, citas y valor ganado.
 *
 * `chats` (0.29.0, R3): la métrica que guía, lo vendido desde conversaciones (la IA y el equipo), los chats, los que
 * atendió y resolvió sola la IA y el tiempo ahorrado, con la semana anterior (`ChatResults`, las cifras del Inicio). Null
 * en un negocio sin chats: su informe queda como antes, sin bloques vacíos.
 */
final class WeeklyReport
{
    /** Las de una tienda (capa semántica). */
    public const METRICS = ['revenue', 'orders', 'aov', 'new_customers', 'conversion_rate'];

    /** Las de un negocio de servicios (MariaDB, las mismas consultas de los Resultados de servicios). */
    public const SERVICES_METRICS = ['contacts', 'leads', 'appointments_booked', 'won', 'won_value'];

    /** Lo de servicios que suma una tienda que también vende servicios. */
    public const BOTH_EXTRA = ['leads', 'appointments_booked', 'won_value'];

    /** Unidad de las cifras de servicios (las de la tienda salen del catálogo de la capa semántica). */
    public const SERVICES_UNITS = ['contacts' => 'count', 'leads' => 'count', 'appointments_booked' => 'count', 'won' => 'count', 'won_value' => 'money'];

    public function __construct(
        private readonly MetricQueryRunner $runner,
        private readonly CurrentWorkspace $current,
        private readonly ChatResults $chats,
    ) {}

    /** Inicio (lunes) de la última semana completa. */
    public static function lastWeekStart(Workspace $workspace, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now($workspace->timezone ?: 'UTC');

        return $now->setTimezone($workspace->timezone ?: 'UTC')->startOfWeek(CarbonImmutable::MONDAY)->subWeek();
    }

    /** @return list<string> las cifras del informe para el tipo de negocio (`store`, `services` o `both`) */
    public static function metricsFor(string $kind): array
    {
        return match ($kind) {
            'services' => self::SERVICES_METRICS,
            'both' => [...self::METRICS, ...self::BOTH_EXTRA],
            default => self::METRICS,
        };
    }

    public static function unit(string $metric): string
    {
        return self::SERVICES_UNITS[$metric] ?? (string) (Catalog::METRICS[$metric]['unit'] ?? 'count');
    }

    public static function label(string $metric): string
    {
        return __('report.metric.'.$metric);
    }

    /** @return array<string, mixed> */
    public function facts(Workspace $workspace, CarbonImmutable $weekStart): array
    {
        return $this->current->run($workspace, function () use ($workspace, $weekStart): array {
            $kind = StrategyContext::for($workspace)->businessType();
            $metrics = self::metricsFor($kind);
            $period = Period::make($workspace->timezone, $weekStart->toDateString(), $weekStart->addDays(6)->toDateString(), 'previous', 'day');
            $now = $this->totals($workspace, $period, $metrics);
            $before = $period->compare !== null ? $this->totals($workspace, $period->compare, $metrics) : [];

            $numbers = [];
            foreach ($metrics as $m) {
                $value = (float) ($now[$m] ?? 0);
                $prev = (float) ($before[$m] ?? 0);
                $numbers[] = ['metric' => $m, 'value' => $value, 'previous' => $prev, 'change' => $prev == 0.0 ? null : round(($value - $prev) / $prev, 4)];
            }

            $insights = Insight::query()->whereIn('status', ['new', 'seen'])->get()
                ->sortByDesc(fn (Insight $i) => [Insight::SEVERITY_ORDER[$i->severity] ?? 0, (float) $i->estimated_impact_ws])
                ->take(3)->values();
            $top = $insights->first();
            $action = $top->recommended_action ?? ($kind === 'services'
                ? ['label' => __('Revisa a quién escribirle hoy y los contactos que esperan respuesta'), 'to' => 'hoy']
                : ['label' => __('Revisa tus clientes en riesgo y prepara una campaña de recuperación'), 'to' => 'analitica/clientes']);

            return [
                'workspace' => ['id' => $workspace->publicId(), 'name' => $workspace->name, 'currency' => $workspace->currency, 'timezone' => $workspace->timezone],
                'kind' => $kind,
                'period' => $period->toArray(),
                'numbers' => $numbers,
                'insights' => $insights->map(fn (Insight $i) => [
                    'id' => $i->publicId(), 'severity' => $i->severity, 'title' => $i->title, 'impact' => $i->estimated_impact_ws,
                    'action' => $i->recommended_action,
                ])->all(),
                'action' => $action,
                'chats' => $this->chats->compare($workspace, $period->from, $period->to, $period->compare->from ?? $period->from->subWeek(), $period->compare->to ?? $period->from),
            ];
        });
    }

    /**
     * Los totales de esas cifras en un periodo: las de la tienda con la capa semántica, las de servicios de MariaDB.
     *
     * @param  list<string>  $metrics
     * @return array<string, float>
     */
    public function totals(Workspace $workspace, Period $period, array $metrics): array
    {
        $out = [];
        $store = array_values(array_intersect($metrics, self::METRICS));
        if ($store !== []) {
            $totals = $this->runner->run($workspace, new MetricQuery($store, [], $period, new Filters))['totals'];
            foreach ($store as $m) {
                $out[$m] = (float) ($totals[$m] ?? 0);
            }
        }
        $services = array_values(array_intersect($metrics, self::SERVICES_METRICS));
        if ($services !== []) {
            $ws = $workspace->id;
            $range = [$period->from->utc(), $period->to->utc()];
            $kpis = ServicesKpis::measure($ws, $period);
            $values = [
                'contacts' => fn () => (float) DB::table('contacts')->where('workspace_id', $ws)->whereNull('deleted_at')->whereNull('merged_into_id')
                    ->whereBetween('created_at', $range)
                    ->where(fn ($q) => $q->whereNull('relationship')->orWhereNotIn('relationship', ContactRelationship::keysWithout('business')))->count(),
                'leads' => fn () => (float) $kpis['leads'],
                'appointments_booked' => fn () => (float) $kpis['appointments_booked'],
                'won' => fn () => (float) DB::table('leads')->where('workspace_id', $ws)->whereBetween('won_at', $range)->count(),
                'won_value' => fn () => (float) $kpis['won_value'],
            ];
            foreach ($services as $m) {
                $out[$m] = $values[$m]();
            }
        }

        return $out;
    }
}
