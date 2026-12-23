<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Predictions\Queries;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Predictions\Jobs\RunPredictionsJob;
use App\Domain\Intelligence\Predictions\Models\PredictionRun;
use App\Domain\Intelligence\Predictions\Support\MlClient;
use App\Domain\Intelligence\Predictions\Support\PredictionSchedule;
use App\Domain\Intelligence\Predictions\Support\PresetSegments;
use App\Domain\Intelligence\Predictions\Support\Reliability;
use App\Domain\Sites\Models\Site;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyDiscount;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * La pantalla de predicciones: estado y precisión de cada modelo, cobertura y distribuciones. Desde la 0.33.0 (R12)
 * también cuándo estará lista cada una (`ready`, de `PredictionSchedule`), el estado de la importación y las próximas
 * corridas (`schedule`) y la estrategia que pone a trabajar cada predicción o atajo de grupo (`strategies`).
 */
final class PredictionsOverview
{
    /** La estrategia que usa cada predicción o atajo de grupo: el botón «Prender» de la pantalla. */
    public const STRATEGIES = [
        'churn' => 'winback',
        'edno' => 'replenishment',
        'next_product' => 'cross_sell',
        'high_value_at_risk' => 'winback',
        'buying_soon' => 'replenishment',
    ];

    public function __construct(private readonly MlClient $ml, private readonly StrategyCatalog $catalog) {}

    /** Cuántos clientes en riesgo lista la pantalla (los de más valor primero). */
    public const AT_RISK_LIMIT = 6;

    /**
     * @param  bool  $names  Si quien mira puede ver los nombres de los contactos (`ws.viewAllContacts`); si no, la lista
     *                       va sin nombre (solo las cifras).
     * @return array<string, mixed>
     */
    public function handle(Workspace $workspace, bool $names = false): array
    {
        $runs = PredictionRun::latestByModel($workspace->id);
        $ml = $this->ml->configured();
        $import = $this->import($workspace);
        $models = [];
        foreach (PredictionRun::MODELS as $key) {
            $run = $runs[$key] ?? null;
            $models[] = [
                'key' => $key,
                'status' => $run !== null ? $run->status : 'never',
                'trained_at' => $run?->trained_at?->toIso8601String(),
                // La última no se pudo calcular: siguen valiendo las de `trained_at` (0.84.0).
                'failed_at' => $run?->failedAt?->toIso8601String(),
                // El error de una que falló es para el registro, no para quien mira la pantalla (0.84.0).
                'reason' => $run !== null && $run->status !== 'failed' ? ($run->metrics['reason'] ?? null) : null,
                'metrics' => (object) Arr::except($run->metrics ?? [], $run?->status === 'failed' ? ['error', 'reason'] : ['error']),
                'params' => $key === 'best_hour' ? ($run->params ?? null) : null,
                'reliability' => Reliability::level($run),
                'ready' => PredictionSchedule::readiness($key, $run, $ml, $import),
            ];
        }
        $base = fn () => DB::table('contacts')->where('workspace_id', $workspace->id)->whereNull('deleted_at')->whereNull('merged_into_id');
        $now = now();

        return [
            'models' => $models,
            'ml_configured' => $ml,
            // `train` o `nightly` si se están calculando ahora: la pantalla lo dice y se pone al día sola (0.84.0).
            'running' => RunPredictionsJob::running($workspace->id),
            'schedule' => [
                'importing' => $import['importing'],
                'imported_at' => $import['imported_at']?->toIso8601String(),
                'next_nightly_at' => PredictionSchedule::nextNightly()->toIso8601String(),
                'next_training_at' => PredictionSchedule::nextTraining()->toIso8601String(),
            ],
            'strategies' => (object) $this->strategies($workspace),
            'presets' => array_combine(PresetSegments::KEYS, array_map(fn (string $k): array => [
                'ready' => PresetSegments::ready($workspace, $k), 'segment' => PresetSegments::existing($workspace, $k)?->publicId(),
            ], PresetSegments::KEYS)),
            'coverage' => [
                'contacts' => $base()->count(),
                'customers' => DB::table('orders')->where('workspace_id', $workspace->id)->where('is_paid', true)->whereNotNull('contact_id')->distinct()->count('contact_id'),
                'with_clv' => $base()->whereNotNull('predicted_clv_12m_ws')->count(),
                'with_churn' => $base()->whereNotNull('churn_band')->count(),
                'with_next_order' => $base()->whereNotNull('expected_next_order_at')->count(),
                'with_affinity' => $base()->whereNotNull('category_affinity')->where('category_affinity', '!=', '[]')->count(),
            ],
            'distributions' => [
                'churn' => $base()->whereNotNull('churn_band')->groupBy('churn_band')->selectRaw('churn_band AS k, count(*) AS n')->pluck('n', 'k'),
                'p_alive' => $this->histogram(array_values($base()->whereNotNull('p_alive')->pluck('p_alive')->map(fn ($v) => (float) $v)->all())),
                'next_order' => [
                    'overdue' => $base()->where('expected_next_order_at', '<', $now)->where('expected_next_order_at', '>=', $now->copy()->subDays(180))->count(),
                    'next_7' => $base()->whereBetween('expected_next_order_at', [$now, $now->copy()->addDays(7)])->count(),
                    'next_30' => $base()->whereBetween('expected_next_order_at', [$now->copy()->addDays(7), $now->copy()->addDays(30)])->count(),
                    'later' => $base()->where('expected_next_order_at', '>', $now->copy()->addDays(30))->count(),
                ],
                'clv_total' => (string) $base()->sum('predicted_clv_12m_ws'),
            ],
            'at_risk' => $this->atRisk($workspace, $names),
            'thresholds' => (array) config('igr-predictions.thresholds'),
            'holdout_days' => (int) config('igr-predictions.holdout_days', 90),
        ];
    }

    /**
     * Los clientes con riesgo alto de irse que más te han comprado (0.61.0): la lista corta para escribirles hoy, con lo
     * que compraron, cuántos pedidos, hace cuánto y la probabilidad de que sigan activos. Sin el permiso de ver
     * contactos, sin nombre.
     *
     * @return array{count: int, revenue: string, top: list<array{id: string, name: ?string, revenue: string, orders: int, last_order_at: ?string, p_alive: ?float}>}
     */
    private function atRisk(Workspace $workspace, bool $names): array
    {
        $high = fn () => DB::table('contacts')->where('workspace_id', $workspace->id)->whereNull('deleted_at')->whereNull('merged_into_id')->where('churn_band', 'high');
        $rows = $high()->orderByDesc('revenue_total_ws')->orderBy('id')->limit(self::AT_RISK_LIMIT)
            ->get(['id', 'revenue_total_ws', 'orders_count', 'last_order_at', 'p_alive']);
        $labels = $names ? HomeConversations::contactNames($rows->pluck('id')->map(fn ($v) => (string) $v)->all()) : [];

        $top = [];
        foreach ($rows as $r) {
            $top[] = [
                'id' => Contact::ID_PREFIX.'_'.$r->id,
                'name' => $names ? ($labels[(string) $r->id] ?? null) : null,
                'revenue' => number_format((float) $r->revenue_total_ws, 2, '.', ''),
                'orders' => (int) $r->orders_count,
                'last_order_at' => HomeConversations::iso($r->last_order_at),
                'p_alive' => $r->p_alive !== null ? round((float) $r->p_alive, 4) : null,
            ];
        }

        return [
            'count' => $high()->count(),
            'revenue' => number_format((float) $high()->sum('revenue_total_ws'), 2, '.', ''),
            'top' => $top,
        ];
    }

    /**
     * Si algún sitio conectado está importando su historia y cuándo terminó la última importación.
     *
     * @return array{importing: bool, imported_at: ?CarbonImmutable}
     */
    private function import(Workspace $workspace): array
    {
        $importing = false;
        $last = null;
        $sites = Site::query()->where('workspace_id', $workspace->id)
            ->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->get(['id', 'backfill_state']);
        foreach ($sites as $site) {
            $state = $site->backfill_state ?? [];
            $status = $state['status'] ?? null;
            if (in_array($status, ['queued', 'running'], true)) {
                $importing = true;
            } elseif ($status === 'completed' && is_string($state['reported_at'] ?? null)) {
                try {
                    $at = CarbonImmutable::parse($state['reported_at']);
                    $last = $last === null || $at->greaterThan($last) ? $at : $last;
                } catch (Throwable) {
                }
            }
        }

        return ['importing' => $importing, 'imported_at' => $last];
    }

    /**
     * La estrategia de cada predicción y atajo, con su nombre, lo que hace y su estado; sin las que no existen, «Próximamente» o
     * fuera del plan (no hay nada que prender).
     *
     * @return array<string, array{key: string, name: string, promise: string, status: string, on: bool}>
     */
    private function strategies(Workspace $workspace): array
    {
        $ctx = StrategyContext::for($workspace);
        $out = [];
        foreach (self::STRATEGIES as $from => $key) {
            $definition = StrategyRegistry::find($key);
            if ($definition === null) {
                continue;
            }
            $status = $this->catalog->evaluate($definition, $ctx)['status'];
            if (in_array($status, ['coming_soon', 'not_in_plan'], true)) {
                continue;
            }
            $text = $this->catalog->texts($key, $ctx);
            $on = in_array($status, StrategyCatalog::ON, true);
            // El cupón que daría, para decirlo (y dejar cambiarlo) antes de prenderla con un clic (0.84.0).
            $out[$from] = ['key' => $key, 'name' => $text['name'], 'promise' => $text['promise'], 'status' => $status, 'on' => $on, 'discount' => $on ? null : StrategyDiscount::of($definition, $ctx)];
        }

        return $out;
    }

    /**
     * @param  list<float>  $values  entre 0 y 1
     * @return list<array{from: float, to: float, n: int}>
     */
    private function histogram(array $values): array
    {
        $bins = array_fill(0, 10, 0);
        foreach ($values as $v) {
            $bins[min(9, (int) floor($v * 10))]++;
        }

        return array_map(fn (int $i) => ['from' => $i / 10, 'to' => ($i + 1) / 10, 'n' => $bins[$i]], array_keys($bins));
    }
}
