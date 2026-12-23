<?php

declare(strict_types=1);

namespace App\Domain\Billing\Platform;

use App\Domain\Billing\Consumption\ConsumptionReport;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Intelligence\Ai\Keys\Actions\SyncAiModelPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **El** consumo de IA de toda la plataforma (0.71.0, Plataforma → IA, modulos.md M21), solo para quien la administra:
 *
 * - **Lo que se le paga al proveedor:** lo de la clave de la plataforma (`ai_usage.source = platform`, siempre Anthropic)
 *   en el mes UTC (como factura Anthropic), con la proyección al cierre al ritmo que va (desde el día
 *   `PROJECT_FROM_DAY`), el mes anterior, por modelo, por función y por día. Es un estimado con los precios de
 *   `igr-ai.pricing` (se muestran para compararlos con la factura).
 * - **Cada cliente:** lo que gastó con la clave de la plataforma frente a su tope y al precio de su plan, la proyección y
 *   lo que gastó con su propia clave (eso lo paga el cliente en su proveedor; no es costo de la plataforma).
 * - **Claves propias:** cuántos negocios tienen una conectada, por proveedor, y lo que gastaron con ellas.
 *
 * Lee `ai_usage` de todos los espacios de trabajo a propósito: es el panel de la plataforma (EnsurePlatformAdmin).
 */
final class PlatformAiUsage
{
    public const MONTHS_BACK = 12;

    public const HISTORY_MONTHS = 6;

    /** Desde qué día del mes se proyecta (el mismo de «Consumo» de cada negocio). */
    public const PROJECT_FROM_DAY = 3;

    /** Clientes en la tabla (los que más gastan). */
    public const MAX_CLIENTS = 500;

    private const SUMS = 'SUM(requests) AS requests, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out, SUM(cache_read) AS cache_read, SUM(cache_write) AS cache_write, SUM(cost_usd) AS cost_usd';

    public function __construct(private readonly AiMeter $meter, private readonly ExchangeRates $fx) {}

    /** @return list<string> del más reciente al más viejo (meses UTC) */
    public static function months(): array
    {
        $now = CarbonImmutable::now('UTC')->startOfMonth();
        $out = [];
        for ($i = 0; $i < self::MONTHS_BACK; $i++) {
            $out[] = $now->subMonthsNoOverflow($i)->format('Y-m');
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function handle(?string $month = null): array
    {
        $months = self::months();
        $month = $month !== null && in_array($month, $months, true) ? $month : $months[0];
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC') ?: CarbonImmutable::now('UTC')->startOfMonth();
        $end = $start->addMonthNoOverflow();
        $now = CarbonImmutable::now('UTC');
        $current = $now->format('Y-m') === $month;
        $days = $start->daysInMonth;
        $elapsed = $current ? $now->day : $days;
        $factor = $current && $elapsed >= self::PROJECT_FROM_DAY && $elapsed < $days ? $days / ConsumptionReport::ran($now) : null;

        $rows = DB::table('ai_usage')->where('date', '>=', $start->toDateString())->where('date', '<', $end->toDateString());
        $platform = (clone $rows)->where('source', 'platform');
        $totals = (clone $platform)->selectRaw(self::SUMS)->first();
        $spent = (float) ($totals->cost_usd ?? 0);
        $previous = (float) DB::table('ai_usage')->where('source', 'platform')
            ->where('date', '>=', $start->subMonthNoOverflow()->toDateString())->where('date', '<', $start->toDateString())->sum('cost_usd');
        $projected = $factor !== null ? round($spent * $factor, 2) : null;

        return [
            'month' => $month,
            'months' => $months,
            'current' => $current,
            'days' => ['elapsed' => $elapsed, 'total' => $days],
            'access' => [
                'enabled' => AiAccess::enabled(),
                'billing' => AiAccess::billing(),
                'platform_pays' => AiAccess::platformPays(),
                'key_configured' => AiAccess::platformKey() !== '',
            ],
            'bill' => [
                'provider' => AiProviders::label(AiProviders::ANTHROPIC),
                'spent_usd' => round($spent, 2),
                'projected_usd' => $projected,
                'previous_usd' => round($previous, 2),
                'cop' => $this->cop($spent, $now),
                'projected_cop' => $projected !== null ? $this->cop($projected, $now) : null,
                ...self::part($totals),
            ],
            'models' => $this->grouped(clone $platform, 'model'),
            'features' => $this->grouped(clone $platform, 'feature'),
            'by_day' => (clone $platform)->selectRaw('date, SUM(cost_usd) AS cost_usd')->groupBy('date')->orderBy('date')->get()
                ->map(fn (\stdClass $r) => ['date' => substr((string) $r->date, 0, 10), 'cost_usd' => round((float) $r->cost_usd, 4)])->values()->all(),
            'clients' => $this->clients(clone $rows, $factor),
            'own' => $this->own(clone $rows),
            'history' => $this->history($start),
            'prices' => $this->prices(),
        ];
    }

    /**
     * @param  'model'|'feature'  $column
     * @return list<array<string, mixed>>
     */
    private function grouped(Builder $query, string $column): array
    {
        $rows = $query->selectRaw("{$column} AS k, ".self::SUMS)->groupBy($column)->orderByDesc('cost_usd')->get()
            ->map(fn (\stdClass $r) => [$column => (string) $r->k, ...self::part($r)])->all();

        return array_values($rows);
    }

    /**
     * Cada cliente con algo de IA en el mes: lo de la plataforma (frente a su tope y al precio del plan) y lo de su clave.
     *
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    private function clients(Builder $rows, ?float $factor): array
    {
        $sums = $rows->selectRaw("workspace_id,
                SUM(CASE WHEN source = 'platform' THEN cost_usd ELSE 0 END) AS platform_usd,
                SUM(CASE WHEN source = 'platform' THEN requests ELSE 0 END) AS platform_requests,
                SUM(CASE WHEN source = 'own' THEN cost_usd ELSE 0 END) AS own_usd,
                SUM(CASE WHEN source = 'own' THEN requests ELSE 0 END) AS own_requests,
                GROUP_CONCAT(DISTINCT CASE WHEN source = 'own' THEN provider END) AS own_providers")
            ->groupBy('workspace_id')->orderByDesc('platform_usd')->orderByDesc('own_usd')->get();
        $total = $sums->count();
        $sums = $sums->take(self::MAX_CLIENTS);
        $workspaces = Workspace::query()->whereIn('id', $sums->pluck('workspace_id')->all())->with('account')->get()->keyBy('id');
        $plans = Plan::query()->get()->keyBy('id');
        $open = DB::table('workspaces')->whereIn('account_id', $workspaces->pluck('account_id')->unique()->all())->where('status', '!=', WorkspaceClosure::STATUS)
            ->selectRaw('account_id, COUNT(*) AS n')->groupBy('account_id')->pluck('n', 'account_id');
        $list = [];
        foreach ($sums as $r) {
            $ws = $workspaces->get($r->workspace_id);
            if (! $ws instanceof Workspace) {
                continue;
            }
            $platform = round((float) $r->platform_usd, 4);
            $budget = $this->meter->budgetFor($ws);
            $account = $ws->account;
            $planId = $account?->getAttribute('plan_id');
            $plan = is_string($planId) ? $plans->get($planId) : null;
            // Lo que paga al mes este negocio, en USD (en un plan de agencia, su parte).
            $price = $plan !== null ? (float) PlanPricing::for($plan, '', (int) ($open[$ws->account_id] ?? 1), (string) $account->getAttribute('billing_cycle'))->perBusiness() : null;
            $list[] = [
                'id' => $ws->publicId(),
                'name' => (string) $ws->name,
                'account' => $account !== null ? ['id' => $account->publicId(), 'name' => (string) $account->name] : null,
                'plan' => $plan !== null ? ['name' => (string) $plan->name, 'price_usd' => $price] : null,
                'platform_usd' => $platform,
                'platform_requests' => (int) $r->platform_requests,
                'projected_usd' => $factor !== null ? round($platform * $factor, 2) : null,
                'budget_usd' => round($budget, 2),
                'pct' => $budget > 0 ? (int) floor($platform * 100 / $budget) : null,
                // Lo que cuesta su IA frente a lo que paga por el plan (sin la de su clave, que paga él). Con la IA por
                // consumo no se compara: se factura aparte.
                'plan_pct' => $price !== null && $price > 0 && ! $plan->ai_by_consumption ? (int) round($platform * 100 / $price) : null,
                'own_usd' => round((float) $r->own_usd, 4),
                'own_requests' => (int) $r->own_requests,
                'own_providers' => array_values(array_filter(explode(',', (string) $r->own_providers))),
            ];
        }

        return ['list' => $list, 'total' => $total];
    }

    /**
     * Las claves propias: cuántos negocios tienen una conectada por proveedor y lo que gastaron con ellas en el mes.
     *
     * @return array{usd: float, workspaces: int, providers: list<array{provider: string, label: string, keys: int, errors: int, usd: float, requests: int}>}
     */
    private function own(Builder $rows): array
    {
        $spent = $rows->where('source', 'own')->selectRaw('provider, SUM(cost_usd) AS usd, SUM(requests) AS requests, COUNT(DISTINCT workspace_id) AS workspaces')
            ->groupBy('provider')->get()->keyBy('provider');
        $keys = DB::table('ai_provider_keys')->selectRaw("provider, COUNT(*) AS n, SUM(status = 'error') AS errors")->groupBy('provider')->get()->keyBy('provider');
        $providers = [];
        $usd = 0.0;
        foreach (AiProviders::ALL as $provider) {
            $s = $spent->get($provider);
            $k = $keys->get($provider);
            $usd += (float) ($s->usd ?? 0);
            $providers[] = ['provider' => $provider, 'label' => AiProviders::label($provider), 'keys' => (int) ($k->n ?? 0), 'errors' => (int) ($k->errors ?? 0),
                'usd' => round((float) ($s->usd ?? 0), 4), 'requests' => (int) ($s->requests ?? 0)];
        }
        $workspaces = (int) DB::table('ai_provider_keys')->distinct()->count('workspace_id');

        return ['usd' => round($usd, 4), 'workspaces' => $workspaces, 'providers' => $providers];
    }

    /** @return list<array{month: string, platform_usd: float, own_usd: float}> */
    private function history(CarbonImmutable $start): array
    {
        $first = $start->subMonthsNoOverflow(self::HISTORY_MONTHS - 1);
        $sums = DB::table('ai_usage')->where('date', '>=', $first->toDateString())->where('date', '<', $start->addMonthNoOverflow()->toDateString())
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') AS ym, SUM(CASE WHEN source = 'platform' THEN cost_usd ELSE 0 END) AS platform, SUM(CASE WHEN source = 'own' THEN cost_usd ELSE 0 END) AS own")
            ->groupBy('ym')->get()->keyBy('ym');
        $out = [];
        for ($i = 0; $i < self::HISTORY_MONTHS; $i++) {
            $ym = $first->addMonthsNoOverflow($i)->format('Y-m');
            $row = $sums->get($ym);
            $out[] = ['month' => $ym, 'platform_usd' => round((float) ($row->platform ?? 0), 2), 'own_usd' => round((float) ($row->own ?? 0), 2)];
        }

        return $out;
    }

    /**
     * Los precios con los que se calcula lo de la plataforma (`igr-ai.pricing`) y el estado de la lista pública.
     *
     * @return array{claude: list<array<string, mixed>>, list: array{count: int, synced_at: string|null, ok: bool|null, error: string|null}}
     */
    private function prices(): array
    {
        $claude = [];
        foreach (AiModels::ids() as $id) {
            $p = (array) config("igr-ai.pricing.{$id}", []);
            $claude[] = ['model' => $id, 'input' => (float) ($p['input'] ?? 0), 'output' => (float) ($p['output'] ?? 0), 'cache_read' => (float) ($p['cache_read'] ?? 0),
                'cache_write' => (float) ($p['cache_write'] ?? 0), 'cache_write_1h' => (float) ($p['cache_write_1h'] ?? 0)];
        }
        /** @var array{ok?: bool, at?: string, error?: string|null}|null $status */
        $status = Cache::get(SyncAiModelPrices::STATUS_KEY);
        $synced = DB::table('ai_model_prices')->max('synced_at');

        return ['claude' => $claude, 'list' => [
            'count' => (int) DB::table('ai_model_prices')->count(),
            'synced_at' => $synced !== null ? CarbonImmutable::parse((string) $synced)->toIso8601String() : null,
            'ok' => is_array($status) ? (bool) ($status['ok'] ?? false) : null,
            'error' => is_array($status) ? ($status['error'] ?? null) : null,
        ]];
    }

    private function cop(float $usd, CarbonImmutable $now): ?float
    {
        if ($usd <= 0.0) {
            return 0.0;
        }
        $cop = $this->fx->convert($usd, 'USD', 'COP', $now->toDateString());

        return $cop === null ? null : round($cop);
    }

    /** @return array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float} */
    private static function part(?\stdClass $r): array
    {
        return [
            'requests' => (int) ($r->requests ?? 0), 'tokens_in' => (int) ($r->tokens_in ?? 0), 'tokens_out' => (int) ($r->tokens_out ?? 0),
            'cache_read' => (int) ($r->cache_read ?? 0), 'cache_write' => (int) ($r->cache_write ?? 0), 'cost_usd' => round((float) ($r->cost_usd ?? 0), 4),
        ];
    }
}
