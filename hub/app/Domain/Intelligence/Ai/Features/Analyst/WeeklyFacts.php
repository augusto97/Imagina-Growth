<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Analyst;

use App\Analytics\Semantic\Catalog;
use App\Analytics\Semantic\Period;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Insights\Queries\TopInsights;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * Hechos del analista semanal (inteligencia.md §6.2): los KPI de la semana frente a
 * la anterior y frente al promedio de las 4 semanas previas, más los 5 hallazgos
 * principales, lo que ya está prendido y lo siguiente que conviene prender. Los
 * cambios llegan ya calculados (el modelo nunca calcula) y sin datos personales.
 */
final class WeeklyFacts
{
    /** Cuántas estrategias por prender van como sugerencia. */
    private const SUGGESTIONS = 3;

    public function __construct(
        private readonly WeeklyReport $report,
        private readonly CurrentWorkspace $current,
        private readonly StrategyCatalog $strategies,
    ) {}

    /**
     * @param  array<string, mixed>|null  $base  los hechos del resumen semanal, si ya se calcularon
     * @return array<string, mixed>
     */
    public function build(Workspace $workspace, CarbonImmutable $weekStart, ?array $base = null): array
    {
        $base ??= $this->report->facts($workspace, $weekStart);

        return $this->current->run($workspace, function () use ($workspace, $weekStart, $base): array {
            $avgPeriod = Period::make($workspace->timezone, $weekStart->subWeeks(4)->toDateString(), $weekStart->subDay()->toDateString(), 'none', 'week');
            // Las cifras del informe (las de una tienda, las de servicios o las dos, E18): nunca «Ventas $0» a quien no vende en línea.
            $metrics = array_values(array_map(fn (array $n): string => (string) $n['metric'], (array) $base['numbers']));
            $avg = $this->report->totals($workspace, $avgPeriod, $metrics);

            $kpis = [];
            foreach ((array) $base['numbers'] as $n) {
                $metric = (string) $n['metric'];
                $unit = WeeklyReport::unit($metric);
                $rate = $unit === 'percent';
                $value = (float) $n['value'];
                $previous = (float) $n['previous'];
                // Las métricas de suma se promedian por semana; las razones (ticket, conversión) ya son del periodo.
                $average = in_array($metric, ['aov', 'conversion_rate'], true) ? (float) ($avg[$metric] ?? 0) : (float) ($avg[$metric] ?? 0) / 4;
                $kpis[] = [
                    'metrica' => $metric,
                    'nombre' => Catalog::METRICS[$metric]['label'] ?? WeeklyReport::label($metric),
                    'unidad' => $unit,
                    'semana' => self::round($value, $unit),
                    'semana_anterior' => self::round($previous, $unit),
                    'cambio_vs_anterior_pct' => $rate ? null : self::change($value, $previous),
                    'promedio_4_semanas' => self::round($average, $unit),
                    'cambio_vs_promedio_pct' => $rate ? null : self::change($value, $average),
                    // Una tasa cambia en puntos, nunca en el porcentaje de un porcentaje (0.84.0).
                ] + ($rate ? ['cambio_vs_anterior_puntos' => self::points($value, $previous), 'cambio_vs_promedio_puntos' => self::points($value, $average)] : []);
            }

            $facts = [
                'negocio' => (string) $workspace->name,
                // store, services o both: un negocio de servicios no tiene ventas en línea ni carritos (E18).
                'tipo_de_negocio' => (string) ($base['kind'] ?? 'store'),
                'moneda' => (string) $workspace->currency,
                'semana' => ['desde' => $weekStart->toDateString(), 'hasta' => $weekStart->addDays(6)->toDateString()],
                'indicadores' => $kpis,
                'hallazgos' => PiiScrubber::scrub(TopInsights::facts($workspace, 5)),
            ] + $this->strategies($workspace);
            // Lo de los chats (0.29.0, R3): solo si el negocio tiene chats; son las mismas cifras del correo y del Inicio.
            if (is_array($base['chats'] ?? null)) {
                $facts['conversaciones'] = [
                    'semana' => $base['chats']['actual'],
                    'semana_anterior' => $base['chats']['anterior'],
                    'cambio_vendido_pct' => $base['chats']['cambio_vendido_pct'],
                ];
            }

            return $facts;
        });
    }

    /**
     * Lo que el negocio ya tiene prendido, para no volver a pedirlo, y lo siguiente que conviene prender (las mismas
     * «Recomendadas para ti» de Estrategias): 0.84.0, R15.
     *
     * @return array{ya_prendido: list<string>, automatizaciones_prendidas: list<string>, sugerencias: list<array{titulo: string, detalle: string, ruta: string}>}
     */
    private function strategies(Workspace $workspace): array
    {
        $ctx = StrategyContext::for($workspace);
        $on = [];
        foreach (StrategyRegistry::all() as $definition) {
            if (in_array($this->strategies->evaluate($definition, $ctx)['status'], StrategyCatalog::ON, true)) {
                $on[] = $this->strategies->texts($definition->key, $ctx)['name'];
            }
        }
        $flows = $ctx->libraryFlows()->filter(fn (object $f) => $f->status === Flow::ACTIVE || ($f->status !== 'archived' && $f->waiting_since !== null));

        return [
            'ya_prendido' => $on,
            'automatizaciones_prendidas' => array_values(array_unique($flows->map(fn (object $f) => (string) $f->template_key)->all())),
            'sugerencias' => array_map(function (string $key) use ($ctx): array {
                $text = $this->strategies->texts($key, $ctx);

                return ['titulo' => __('Prende «:name»', ['name' => $text['name']]), 'detalle' => $text['promise'], 'ruta' => 'estrategias/'.$key];
            }, $this->strategies->suggestions($ctx, self::SUGGESTIONS)),
        ];
    }

    private static function round(float $value, string $unit): float
    {
        return match ($unit) {
            'percent' => round($value, 5),
            'money' => round($value),
            default => round($value, 1),
        };
    }

    private static function points(float $value, float $base): ?float
    {
        return $base == 0.0 ? null : round(($value - $base) * 100, 1);
    }

    private static function change(float $value, float $base): ?float
    {
        return $base == 0.0 ? null : round(($value - $base) / $base * 100, 1);
    }
}
