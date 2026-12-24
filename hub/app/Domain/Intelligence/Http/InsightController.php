<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Http;

use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Intelligence\Insights\Actions\ReopenInsight;
use App\Domain\Intelligence\Insights\Actions\RunInsightAction;
use App\Domain\Intelligence\Insights\Actions\UpdateAssumption;
use App\Domain\Intelligence\Insights\DetectorCatalog;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Insights\Queries\ActionedSales;
use App\Domain\Intelligence\Insights\Queries\OpenInsights;
use App\Domain\Intelligence\Insights\Support\Assumptions;
use App\Domain\Intelligence\Insights\Support\InsightDiscount;
use App\Domain\Intelligence\Insights\Support\InsightPresenter;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Strategies\Http\StrategyController;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Hallazgos (inteligencia.md §5). Rutas en routes/api/insights.php. */
final class InsightController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly ActionedSales $sales, private readonly OpenInsights $open) {}

    /** GET /api/w/{ws}/insights?status=open|snoozed|actioned|dismissed|expired&category=&severity= */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $this->open->settle($this->current->get());
        $status = (string) $request->query('status', 'open');
        $category = (string) $request->query('category', '');
        $severity = (string) $request->query('severity', '');
        $keys = $category !== '' ? array_column(array_filter(DetectorCatalog::all(), fn ($e) => $e['category'] === $category), 'key') : null;
        $insights = Insight::query()
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['new', 'seen']))
            ->when(in_array($status, ['snoozed', 'dismissed', 'actioned', 'expired'], true), fn ($q) => $q->where('status', $status))
            ->when($keys !== null, fn ($q) => $q->whereIn('detector_key', $keys))
            ->when($severity !== '', fn ($q) => $q->where('severity', $severity))
            ->orderByDesc('updated_at')->limit(200)->get()
            ->sortByDesc(fn (Insight $i) => [Insight::SEVERITY_ORDER[$i->severity] ?? 0, (float) $i->estimated_impact_ws])
            ->values();
        $currency = $this->currency();
        // Lo que vendió cada atendida desde que se atendió (R11).
        $outcomes = $status === 'actioned' ? $this->sales->forInsights($this->current->get(), $insights) : [];
        $ctx = StrategyContext::for($this->current->get());

        return response()->json([
            'data' => $insights->map(fn (Insight $i) => InsightPresenter::make($i, $currency, $outcomes[$i->publicId()] ?? null, InsightDiscount::of($i, $ctx))),
            'meta' => $this->summary(),
        ]);
    }

    /** GET /api/w/{ws}/insights/{insight} — marca «visto». */
    public function show(string $insight): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $this->open->settle($this->current->get());
        $model = Insight::findByPublicId($insight) ?? abort(404);
        if ($model->status === 'new') {
            $model->forceFill(['status' => 'seen'])->save();
        }
        $outcome = $model->status === 'actioned' ? ($this->sales->forInsights($this->current->get(), [$model])[$model->publicId()] ?? null) : null;

        return response()->json($this->present($model, $outcome));
    }

    /**
     * PATCH /api/w/{ws}/insights/{insight} {status: dismissed|actioned|seen|snoozed, days?: 1|3|7|30}
     * «snoozed» la pospone esos días (vuelve sola a abierta); «seen» la reabre.
     */
    public function update(Request $request, string $insight, RecordAuditLog $audit, ReopenInsight $reopen): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'status' => ['required', 'in:dismissed,actioned,seen,snoozed'],
            'days' => ['required_if:status,snoozed', 'nullable', 'integer', 'in:'.implode(',', Insight::SNOOZE_DAYS)],
        ]);
        $model = Insight::findByPublicId($insight) ?? abort(404);
        $snooze = $data['status'] === 'snoozed';
        if ($data['status'] === 'seen' && $model->status === 'actioned') {
            $reopen->handle($this->current->get(), $model);

            return response()->json($this->present($model));
        }
        $model->forceFill([
            'status' => $data['status'],
            'dismissed_at' => in_array($data['status'], ['dismissed', 'actioned'], true) ? now() : null,
            'snoozed_until' => $snooze ? now()->addDays((int) $data['days']) : null,
        ])->save();
        $audit->handle('insight.'.$data['status'], $model, ['detector' => $model->detector_key] + ($snooze ? ['days' => (int) $data['days']] : []), $model->workspace_id);

        return response()->json($this->present($model));
    }

    /** POST /api/w/{ws}/insights/{insight}/act {discount?} — «Hacer ahora» con 1 clic; `discount`, el cupón que se eligió dar (0, ninguno). */
    public function act(Request $request, string $insight, RunInsightAction $run): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['discount' => StrategyController::DISCOUNT], attributes: ['discount' => __('descuento')]);
        $model = Insight::findByPublicId($insight) ?? abort(404);
        // Prender una estrategia desde aquí pide lo mismo que prenderla en su pantalla (StrategyController).
        $action = (array) ($model->recommended_action ?? []);
        if (($action['kind'] ?? null) === 'activate_strategy') {
            $payload = (array) ($action['payload'] ?? []);
            foreach (StrategyRegistry::find((string) ($payload['strategy_key'] ?? ''))->abilities ?? [] as $ability) {
                Gate::authorize('ws.'.$ability);
            }
        }
        /** @var User $user */
        $user = $request->user();
        try {
            $result = $run->handle($model, $user, isset($data['discount']) ? (int) $data['discount'] : null);
        } catch (InvalidFlow $e) {
            throw $e->toValidationException();
        }

        return response()->json($result + ['insight' => $this->present($model->refresh())]);
    }

    /** GET /api/w/{ws}/insights/settings — supuestos editables y estado de cada detector. */
    public function settings(Assumptions $assumptions): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $runs = InsightEngine::runs($this->current->get());
        $orders = $this->ordersArrive();

        return response()->json([
            'assumptions' => $assumptions->describe($orders),
            'detectors' => array_map(fn (array $e) => [
                'number' => $e['number'], 'key' => $e['key'], 'category' => $e['category'], 'cadence' => $e['cadence'], 'phase' => $e['phase'],
                'enabled' => $e['class'] !== null,
                'last_run' => $e['class'] === null ? ['status' => 'disabled'] : ($runs[$e['key']] ?? null),
            ], $orders ? DetectorCatalog::all() : DetectorCatalog::withoutOrders()),
        ]);
    }

    /** ¿Le llegan o le llegaron pedidos (0.95.0, `WorkspaceFeatures`)? Si todavía no se sabe con qué está hecha su web, sí. */
    private function ordersArrive(): bool
    {
        return app(WorkspaceFeatures::class)->for($this->current->get())['capabilities']['orders'] !== false;
    }

    /** PUT /api/w/{ws}/insights/assumptions/{key} {value: number|null} — null vuelve al valor por defecto. */
    public function assumption(Request $request, string $key, UpdateAssumption $update, Assumptions $assumptions): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['value' => ['present', 'nullable', 'numeric']]);
        abort_unless(in_array($key, Assumptions::keys(), true), 404);
        /** @var User $user */
        $user = $request->user();
        $updated = $update->handle($key, $data['value'] === null ? null : (float) $data['value'], $user->id);
        $assumptions->forget();

        return response()->json(['assumptions' => $assumptions->describe($this->ordersArrive()), 'updated' => $updated]);
    }

    /**
     * `actioned_sales`: lo que vendieron las atendidas este mes desde que se atendieron, sin contar dos veces un mismo
     * flujo o campaña (ActionedSales::total, R11); `measured` dice cuántas se miden en ventas.
     *
     * @return array{open: int, impact_open: float, actioned_month: int, impact_actioned_month: float, actioned_sales: array{revenue: string, orders: int, measured: int}, snoozed: int, by_category: array<string, int>}
     */
    private function summary(): array
    {
        $open = Insight::query()->whereIn('status', ['new', 'seen'])->get(['detector_key', 'estimated_impact_ws']);
        $snoozed = Insight::query()->where('status', 'snoozed')->count();
        $actioned = Insight::query()->where('status', 'actioned')->where('dismissed_at', '>=', now()->startOfMonth())->get(['id', 'status', 'estimated_impact_ws', 'recommended_action', 'dismissed_at', 'updated_at']);
        $byCategory = array_fill_keys(DetectorCatalog::CATEGORIES, 0);
        foreach ($open as $i) {
            $byCategory[DetectorCatalog::category((string) $i->detector_key)]++;
        }

        return [
            'open' => $open->count(),
            'impact_open' => round($open->sum(fn (Insight $i) => (float) $i->estimated_impact_ws), 2),
            'actioned_month' => $actioned->count(),
            'impact_actioned_month' => round($actioned->sum(fn (Insight $i) => (float) $i->estimated_impact_ws), 2),
            'actioned_sales' => $this->sales->total($this->current->get(), $actioned),
            'snoozed' => $snoozed,
            'by_category' => $byCategory,
            'checked_at' => InsightEngine::lastGoodRun($this->current->get()),
        ];
    }

    /**
     * @param  array{revenue: string, orders: int, since: string}|null  $outcome
     * @return array<string, mixed>
     */
    private function present(Insight $insight, ?array $outcome = null): array
    {
        return InsightPresenter::make($insight, $this->currency(), $outcome, InsightDiscount::of($insight, StrategyContext::for($this->current->get())));
    }

    private function currency(): string
    {
        return (string) ($this->current->get()->currency ?: 'COP');
    }
}
