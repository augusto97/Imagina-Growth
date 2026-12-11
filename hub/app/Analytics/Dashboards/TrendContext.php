<?php

declare(strict_types=1);

namespace App\Analytics\Dashboards;

use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lo que necesita una gráfica de tiempo para explicar el cambio (0.33.0, R9, docs/modulos.md M05):
 *
 * - `previous`: la serie del periodo de comparación con la misma granularidad, que la SPA alinea por posición con la del
 *   periodo (el día 1 contra el día 1) y dibuja punteada.
 * - `markers`: los días en que se prendió una estrategia o salió una campaña, con su nombre y el periodo (día, semana o
 *   mes) donde cae en la gráfica. Hasta `MAX_MARKERS`, del más viejo al más nuevo.
 *
 * Solo hechos guardados: `workspace_strategies.activated_at` y `campaigns.started_at`, siempre filtrados por el espacio
 * de trabajo.
 */
final class TrendContext
{
    public const MAX_MARKERS = 20;

    /**
     * @param  list<string>  $metrics
     * @return list<array<string, mixed>>|null
     */
    public static function previous(MetricQueryRunner $runner, Workspace $workspace, Period $period, array $metrics, Filters $filters): ?array
    {
        if ($period->compare === null) {
            return null;
        }
        $compare = new Period($period->compare->from, $period->compare->to, $period->timezone, $period->granularity);

        return $runner->run($workspace, new MetricQuery($metrics, ['date'], $compare, $filters))['rows'];
    }

    /** @return list<array{date: string, bucket: string, kind: 'strategy'|'campaign', name: string}> */
    public static function markers(Workspace $workspace, Period $period, StrategyCatalog $catalog): array
    {
        $ctx = StrategyContext::for($workspace);
        $out = [];
        $strategies = DB::table('workspace_strategies')->where('workspace_id', $workspace->id)->whereNotNull('activated_at')
            ->where('activated_at', '>=', $period->fromUtc())->where('activated_at', '<', $period->toUtc())
            ->orderBy('activated_at')->limit(self::MAX_MARKERS)->get(['strategy_key', 'activated_at']);
        foreach ($strategies as $row) {
            $out[] = self::marker($period, (string) $row->activated_at, 'strategy', $catalog->texts((string) $row->strategy_key, $ctx)['name']);
        }
        $campaigns = DB::table('campaigns')->where('workspace_id', $workspace->id)->whereNotNull('started_at')
            ->where('started_at', '>=', $period->fromUtc())->where('started_at', '<', $period->toUtc())
            ->orderBy('started_at')->limit(self::MAX_MARKERS)->get(['name', 'started_at']);
        foreach ($campaigns as $row) {
            $out[] = self::marker($period, (string) $row->started_at, 'campaign', (string) $row->name);
        }
        usort($out, fn (array $a, array $b) => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);

        return array_slice($out, 0, self::MAX_MARKERS);
    }

    /**
     * El día del marcador en la zona del negocio y la clave del periodo de la serie donde cae (las semanas empiezan el
     * lunes, como `Period::buckets`).
     *
     * @param  'strategy'|'campaign'  $kind
     * @return array{date: string, bucket: string, kind: 'strategy'|'campaign', name: string}
     */
    private static function marker(Period $period, string $utc, string $kind, string $name): array
    {
        $day = CarbonImmutable::parse($utc, 'UTC')->setTimezone($period->timezone)->startOfDay();
        $bucket = match ($period->granularity) {
            'week' => $day->subDays($day->dayOfWeekIso - 1),
            'month' => $day->startOfMonth(),
            default => $day,
        };

        return ['date' => $day->format('Y-m-d'), 'bucket' => $bucket->format('Y-m-d'), 'kind' => $kind, 'name' => $name];
    }
}
