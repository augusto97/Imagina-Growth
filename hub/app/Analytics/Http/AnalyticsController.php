<?php

declare(strict_types=1);

namespace App\Analytics\Http;

use App\Analytics\Dashboards\ChannelsDashboard;
use App\Analytics\Dashboards\CouponsDashboard;
use App\Analytics\Dashboards\CustomersDashboard;
use App\Analytics\Dashboards\Dashboard;
use App\Analytics\Dashboards\FunnelDashboard;
use App\Analytics\Dashboards\GeographyDashboard;
use App\Analytics\Dashboards\HdyhauDashboard;
use App\Analytics\Dashboards\MessagingDashboard;
use App\Analytics\Dashboards\OverviewDashboard;
use App\Analytics\Dashboards\ProductsDashboard;
use App\Analytics\Dashboards\ProfitabilityDashboard;
use App\Analytics\Dashboards\SearchesDashboard;
use App\Analytics\Dashboards\ServicesDashboard;
use App\Analytics\Dashboards\SummaryDashboard;
use App\Analytics\Semantic\Catalog;
use App\Analytics\Semantic\City;
use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\HistoryStart;
use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/** Tableros de M05 y consultas de la capa semántica. */
final class AnalyticsController
{
    /** @var array<string, class-string<Dashboard>> */
    public const DASHBOARDS = [
        'overview' => OverviewDashboard::class,
        'funnel' => FunnelDashboard::class,
        'channels' => ChannelsDashboard::class,
        'customers' => CustomersDashboard::class,
        'products' => ProductsDashboard::class,
        'searches' => SearchesDashboard::class,
        'geography' => GeographyDashboard::class,
        'coupons' => CouponsDashboard::class,
        'messaging' => MessagingDashboard::class,
        'profitability' => ProfitabilityDashboard::class,
        'services' => ServicesDashboard::class,
        'hdyhau' => HdyhauDashboard::class,
        // El Resumen de Resultados (la entrada de la sección): ventas, dinero generado por estrategia y por canal.
        'summary' => SummaryDashboard::class,
    ];

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET /api/w/{ws}/analytics/{dashboard} */
    public function dashboard(Request $request, string $dashboard): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $class = self::DASHBOARDS[$dashboard] ?? abort(404);
        $workspace = $this->current->get();
        $period = $this->period($request)->since($dashboard === 'services' ? HistoryStart::services($workspace) : HistoryStart::of($workspace));
        $filters = Filters::fromRequest($request);
        $key = 'dash2:'.$dashboard.':'.md5((string) json_encode([$period->toArray(), $filters->toArray()]));

        $started = microtime(true);
        // Con la hora en que se calcularon (0.84.0, M2): la pantalla dice de cuándo son las cifras.
        $cached = MetricQueryRunner::remember($workspace, $key, fn () => ['as_of' => now()->toIso8601String(), 'data' => app($class)->handle($workspace, $period, $filters)]);
        $data = $cached['data'];
        if ($dashboard === 'overview' || $dashboard === 'summary') {
            $data['insights'] = OverviewDashboard::topInsights();
            $data['insights_at'] = InsightEngine::lastGoodRun($workspace);
        }

        return response()->json([
            'dashboard' => $dashboard,
            'period' => $period->toArray(),
            'filters' => $filters->toArray(),
            'currency' => $workspace->currency,
            'as_of' => $cached['as_of'],
            'data' => $data,
            'orders_without_rate' => $this->ordersWithoutRate($workspace, $period),
            'orders_without_device' => $this->ordersWithoutDevice($workspace, $period, $filters),
            'took_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
    }

    /** Pedidos pagados en otra moneda que no suman todavía porque ese día no había tasa de cambio (0.75.0): se dice, no se calla. */
    private function ordersWithoutRate(Workspace $workspace, Period $period): int
    {
        return (int) MetricQueryRunner::remember($workspace, 'orders:norate:'.$period->fromUtc().$period->toUtc(), fn () => DB::table('orders')
            ->where('workspace_id', $workspace->id)->where('is_paid', true)->whereNull('total_ws')->where('currency', '<>', (string) $workspace->currency)
            ->where('paid_at', '>=', $period->fromUtc())->where('paid_at', '<', $period->toUtc())->count());
    }

    /** Con el filtro de dispositivo, los pedidos pagados que no dicen desde cuál se compró y por eso quedan por fuera (0.76.0). */
    private function ordersWithoutDevice(Workspace $workspace, Period $period, Filters $filters): int
    {
        if ($filters->device === null) {
            return 0;
        }
        $rest = $filters->withoutDevice();

        return (int) MetricQueryRunner::remember($workspace, 'orders:nodevice:'.md5((string) json_encode([$period->fromUtc(), $period->toUtc(), $rest->toArray()])),
            fn () => $rest->applyToOrders(MoneyGenerated::paidOrders($workspace->id, $period->from, $period->to), $workspace)->whereNull('orders.wc_attribution->device_type')->count());
    }

    /** GET /api/w/{ws}/analytics/cities?search= — ciudades con pedidos, para el filtro (0.76.0). */
    public function cities(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $search = $request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? '';

        return response()->json(['data' => City::withOrders($this->current->get(), (string) $search)]);
    }

    /** GET /api/w/{ws}/analytics/metrics — catálogo con las definiciones («¿Cómo se calcula?»). */
    public function metrics(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(['metrics' => Catalog::metrics(), 'dimensions' => array_map(fn ($d) => $d['label'], Catalog::DIMENSIONS)]);
    }

    /** GET /api/w/{ws}/analytics/query?metrics=revenue,orders&dimensions=date — consulta estructurada (la usará la IA de la Fase 4). */
    public function query(Request $request, MetricQueryRunner $runner): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $split = fn (string $key) => array_values(array_filter(explode(',', (string) $request->query($key, ''))));
        try {
            $query = new MetricQuery($split('metrics') ?: ['revenue'], $split('dimensions'), $this->period($request)->since(HistoryStart::of($this->current->get())), Filters::fromRequest($request), min(500, max(1, (int) $request->query('limit', 100))));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['period' => $query->period->toArray()] + $runner->run($this->current->get(), $query));
    }

    private function period(Request $request): Period
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'compare' => ['nullable', 'in:previous,month,year,none'],
            'granularity' => ['nullable', 'in:day,week,month'],
        ]);
        try {
            return Period::make($this->current->get()->timezone, $data['from'] ?? null, $data['to'] ?? null, $data['compare'] ?? null, $data['granularity'] ?? null);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }
}
