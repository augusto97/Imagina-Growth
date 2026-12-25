<?php

declare(strict_types=1);

namespace App\Domain\Home\Queries;

use App\Analytics\Semantic\HistoryStart;
use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefPresenter;
use App\Domain\Home\Brief\MorningBrief;
use App\Domain\Onboarding\Queries\OnboardingState;
use App\Domain\Services\Queries\ServicesKpis;
use App\Domain\Sites\Health\SiteHealth;
use App\Domain\Sites\Models\Site;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyPotential;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * El Inicio, el tablero del dueño (docs/diseno/rediseno-v2.md §5), en una sola llamada:
 *
 * 1. `money`: el dinero generado del mes y del anterior (MoneyGenerated) con el desglose por estrategia y, desde la 0.29.0,
 *    en sus partes (`parts`: los chats con la IA, el equipo y los leads, automatizaciones, campañas y lo demás).
 * 2. `potential`: con el dinero en cero o bajo, el potencial más grande de una estrategia sin prender.
 * 3. `today`: «Para hoy», la lista única de `MorningBrief` (0.89.0, docs/diseno/se-mantiene-solo.md §2): `points`, hasta tres de grupos
 *    distintos; `more`, los demás; `quiet`, cómo fue ayer si no hay nada por arreglar; e `importing`, el historial que está llegando.
 * 4. `strategies`: las activas con su resultado del mes. La que conviene prender es un punto de «Para hoy» desde la 0.89.0.
 * 5. `kpis`: ventas, pedidos, clientes nuevos y recurrentes del mes (o contactos y clientes ganados en servicios) con
 *    una serie de 30 días para la minigráfica.
 * 6. `health`: los sitios que no están al día (solo si hay alguno).
 *
 * Desde la 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §4), la conversación que vende va primero (HomeConversations):
 * `alerts` (lo que frena ventas), `conversations` (quién espera, lo que hizo la IA hoy, ventas desde conversaciones,
 * el embudo del mes y el tiempo ahorrado), `away` («Mientras no estabas»), `night` («Mientras dormías», 0.33.0: lo que
 * atendió y vendió la IA fuera del horario del equipo) y `first_week` («La primera semana de tu agente»). Lo que el agente necesita del
 * equipo va en «Para hoy» (0.89.0). Las estrategias activas traen el cambio frente al mes anterior. Sin la bandeja en el plan, sin
 * bloques de chats.
 *
 * Lo caro (dinero, KPI, potencial, resultados) va en caché por espacio de trabajo con la versión de la ingesta y la
 * de las estrategias; lo que cambia a cada rato (conversaciones, contactos, recomendaciones, estados) se lee en vivo.
 */
final class HomeOverview
{
    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly StrategyCatalog $catalog,
        private readonly StrategyPotential $potential,
        private readonly MetricQueryRunner $metrics,
        private readonly OnboardingState $onboarding,
        private readonly SiteHealth $health,
        private readonly HomeConversations $conversations,
        private readonly HomeMoney $earned,
        private readonly MorningBrief $brief,
        private readonly Yesterday $yesterday,
        private readonly CurrentWorkspace $current,
    ) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, ?User $user, bool $visit = true): array
    {
        $ctx = StrategyContext::for($workspace);
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $currency = (string) ($workspace->currency ?: 'COP');
        $results = $this->catalog->results($ctx);
        $money = $this->moneyBlock($workspace, $ctx, $results);
        $potentials = $this->potential->forWorkspace($workspace);
        $setup = $this->onboarding->summary($workspace, $ctx, $user);
        $first = trim(explode(' ', trim((string) $user?->name))[0] ?? '');
        $chats = $ctx->module('inbox');
        $today = $this->context($workspace, $user, $ctx);
        $names = $user !== null && Gate::forUser($user)->allows('ws.viewAllContacts');
        $texts = $user !== null && Gate::forUser($user)->allows('ws.useInbox');

        return [
            'workspace' => ['name' => $workspace->name, 'currency' => $currency, 'timezone' => $tz],
            'greeting' => ['name' => $first !== '' ? $first : null],
            'period' => ['key' => 'month', 'from' => $results['month']['from'], 'to' => $results['month']['to']],
            'business_type' => $ctx->salesType(),
            'setup' => $setup,
            'alerts' => MorningBrief::alerts($workspace, $today, $this->conversations),
            'conversations' => $chats ? $this->conversations->conversations($workspace, $ctx, $tz, $names, $texts) : null,
            'away' => $chats ? $this->conversations->away($workspace, $user, $tz, $visit) : null,
            'night' => $chats && $ctx->module('ai_agent') ? $this->conversations->night($workspace) : null,
            'first_week' => $chats && $ctx->module('ai_agent') ? $this->conversations->firstWeek($workspace, $ctx) : null,
            'money' => $money,
            'potential' => $money['low'] ? $this->earned->topPotential($workspace, $ctx) : null,
            'today' => $this->today($workspace, $today, $visit),
            'strategies' => $this->strategies($ctx, $potentials, $results['strategies'], $this->catalog->previousResults($ctx)['strategies']),
            'kpis' => $this->kpis($workspace, $ctx, $tz),
            'health' => $this->healthNotices($workspace),
        ];
    }

    /**
     * Las estrategias que hoy salen en «Para hoy» de la persona, con la misma lista que arma el Inicio (0.20.0: las
     * estrategias sugeridas en cada sección no repiten lo que ya está ahí, SectionStrategies).
     *
     * @return list<string>
     */
    public function todayStrategies(Workspace $workspace, ?User $user): array
    {
        $points = $this->brief->for($workspace, $this->context($workspace, $user, StrategyContext::for($workspace)))->all();

        $strategies = array_unique(array_merge([], ...array_map(fn (BriefPoint $p) => MorningBrief::about($p)[1], $points)));

        return array_values(array_filter($strategies, fn (string $key) => StrategyRegistry::find($key) !== null));
    }

    /** Para quién es «Para hoy»: su rol en este negocio (sin una petición de por medio, el que tenga la persona). */
    private function context(Workspace $workspace, ?User $user, StrategyContext $ctx): BriefContext
    {
        $role = $this->current->role() ?? ($user !== null ? ResolveWorkspace::roleFor($user, $workspace) : null) ?? WorkspaceRole::Viewer;

        return new BriefContext(CarbonImmutable::now((string) ($workspace->timezone ?: 'America/Bogota')), $ctx, $role, $user !== null ? (string) $user->getKey() : null);
    }

    /**
     * «Para hoy» como lo pinta la pantalla. En una visita de verdad (no la precarga) los tres primeros quedan como vistos.
     *
     * @return array{points: list<array<string, mixed>>, more: list<array<string, mixed>>, quiet: array{date: string, text: string}|null, importing: array{progress: int, to: string}|null}
     */
    private function today(Workspace $workspace, BriefContext $context, bool $visit): array
    {
        $brief = $this->brief->for($workspace, $context);
        $presented = BriefPresenter::present($workspace, $context, $brief, markSeen: $visit);
        $import = $context->strategies->import();

        return $presented + [
            'quiet' => $brief->all() === [] && $context->strategies->module('inbox') ? $this->quiet($workspace, $context->now) : null,
            'importing' => in_array($import['status'], ['queued', 'running'], true)
                ? ['progress' => (int) round(((float) ($import['progress'] ?? 0)) * 100), 'to' => 'sitios/st_'.$import['site_id']] : null,
        ];
    }

    /** @return array{date: string, text: string} cómo fue ayer, con las palabras del resumen de la mañana; sin texto si no hubo chats ni ventas */
    private function quiet(Workspace $workspace, CarbonImmutable $now): array
    {
        $facts = $this->yesterday->of($workspace, $now);

        return ['date' => $facts['date'], 'text' => Yesterday::inWords($workspace, $facts, __('home.daily.yesterday'))];
    }

    /**
     * @param  array{month: array{from: string, to: string}, strategies: array<string, array<string, mixed>>, breakdown: list<array<string, mixed>>}  $results
     * @return array<string, mixed>
     */
    private function moneyBlock(Workspace $workspace, StrategyContext $ctx, array $results): array
    {
        [$from, $to] = MoneyGenerated::month($workspace);
        [$prevFrom, $prevTo] = MoneyGenerated::sameStretchLastMonth($workspace);
        $month = $this->earned->month($workspace);
        $previous = MetricQueryRunner::remember($workspace, 'home:money:'.MoneyGenerated::stretchKey($prevFrom, $prevTo), fn () => $this->money->forWorkspace($workspace, $prevFrom, $prevTo));
        $parts = MetricQueryRunner::remember($workspace, 'home:money-parts:'.$from->toDateString(), fn () => $this->money->parts($workspace, $from, $to));
        $total = (float) $month['total'];
        // Un negocio que empezó a mitad del mes pasado no tiene contra qué compararse (0.84.0).
        $comparable = HistoryStart::covers(HistoryStart::of($workspace), $prevFrom, $prevTo);
        $prev = $comparable ? (float) $previous['total'] : 0.0;
        $daily = $this->moneyDaily($workspace, $from, $to, $prevFrom);
        $breakdown = [];
        foreach ($results['breakdown'] as $row) {
            if ((float) $row['revenue'] <= 0) {
                continue;
            }
            $key = $row['strategy'];
            $breakdown[] = $row + ['name' => $key !== null ? $this->catalog->texts($key, $ctx)['name'] : __('home.money.buckets.'.$row['bucket'])];
        }

        return [
            'total' => $month['total'],
            'orders' => $month['orders'],
            'store_total' => $month['store_total'],
            'share_pct' => $month['share_pct'],
            'previous' => ['total' => $previous['total'], 'orders' => $previous['orders'], 'share_pct' => $previous['share_pct'], 'from' => $previous['from'], 'to' => $previous['to']],
            'change_pct' => $prev > 0 ? round(($total - $prev) / $prev * 100, 1) : null,
            'breakdown' => $breakdown,
            'parts' => MoneyGenerated::shown($parts),
            'daily' => $comparable ? $daily : ['previous' => []] + $daily,
            'low' => $this->earned->low($workspace, $ctx),
        ];
    }

    /**
     * El dinero generado de cada día del mes hasta hoy y de cada día del mes anterior completo (0.61.0): la gráfica de
     * «cómo va el mes» de «Tu dinero del mes», con la regla de `MoneyGenerated::series` (la suma de `current` es `total`).
     *
     * @return array{current: list<float>, previous: list<float>, days_in_month: int}
     */
    private function moneyDaily(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $today = CarbonImmutable::now($tz)->startOfDay()->max($from)->min($to->subDay());
        $days = fn (CarbonImmutable $start, CarbonImmutable $last): array => array_map(
            fn (int $i) => $start->addDays($i)->toDateString(),
            range(0, (int) $start->diffInDays($last)),
        );
        $current = MetricQueryRunner::remember($workspace, 'home:money-daily:'.$today->toDateString(), fn () => $this->money->series($workspace, $from, $to, 'day', $tz, $days($from, $today)));
        $previous = MetricQueryRunner::remember($workspace, 'home:money-daily:'.$prevFrom->toDateString().':month', fn () => $this->money->series($workspace, $prevFrom, $from, 'day', $tz, $days($prevFrom, $from->subDay())));

        return [
            'current' => array_map(fn (array $row) => (float) $row['total'], $current),
            'previous' => array_map(fn (array $row) => (float) $row['total'], $previous),
            'days_in_month' => $from->daysInMonth,
        ];
    }

    /**
     * Las activas, de la que más generó este mes a la que menos, con lo del mes anterior y el cambio (0.15.0,
     * investigación de competencia #14).
     *
     * @param  array<string, array<string, mixed>|null>  $potentials
     * @param  array<string, array<string, mixed>>  $results
     * @param  array<string, array<string, mixed>>  $previous  los resultados del mes anterior
     * @return array{active: list<array<string, mixed>>}
     */
    private function strategies(StrategyContext $ctx, array $potentials, array $results, array $previous = []): array
    {
        $active = [];
        foreach (StrategyRegistry::all() as $definition) {
            if (in_array($this->catalog->evaluate($definition, $ctx)['status'], StrategyCatalog::ON, true)) {
                $now = (float) ($results[$definition->key]['revenue'] ?? 0);
                $before = (float) ($previous[$definition->key]['revenue'] ?? 0);
                $active[] = $this->catalog->present($definition, $ctx, $potentials, $results) + [
                    'previous_revenue' => number_format($before, 2, '.', ''),
                    'change_pct' => $before > 0 ? round(($now - $before) / $before * 100, 1) : null,
                ];
            }
        }
        usort($active, fn (array $a, array $b) => (float) ($b['result']['revenue'] ?? 0) <=> (float) ($a['result']['revenue'] ?? 0));

        return ['active' => $active];
    }

    /**
     * «Tu negocio»: los KPI que aplican según el tipo de negocio (`applicable`, en orden, con su unidad y su ayuda en
     * `definitions`): una tienda ve ventas, pedidos y clientes; un negocio sin tienda, contactos, primera respuesta,
     * citas, tasa de cierre y valor ganado (nada de pedidos ni carritos, §11.2); «tienda + servicios», los dos grupos. Una tienda
     * que no manda sus pedidos (0.95.0, `StrategyContext::sellsByChat`), lo que le pagaron y sus contactos, sin citas.
     *
     * @return array<string, mixed>
     */
    private function kpis(Workspace $workspace, StrategyContext $ctx, string $tz): array
    {
        $now = CarbonImmutable::now($tz);
        // Contra el mismo tramo del mes anterior (del 1 al mismo día), no contra los días de antes (0.26.1).
        $type = $ctx->salesType();
        $month = Period::make($tz, $now->startOfMonth()->toDateString(), $now->toDateString(), 'month', 'day')
            ->since($type === 'services' ? HistoryStart::services($workspace) : HistoryStart::of($workspace));
        $series = Period::make($tz, $now->subDays(29)->toDateString(), $now->toDateString(), 'none', 'day');
        $services = $type === 'services' || $type === 'both'
            ? MetricQueryRunner::remember($workspace, 'home:kpis:services:'.$now->toDateString(), fn () => $this->servicesKpis($workspace, $month, $series)) : null;
        $parts = [];
        if ($type === 'store' || $type === 'both') {
            $parts[] = $this->storeKpis($workspace, $month, $series);
        }
        if ($services !== null && $ctx->sellsByChat()) {
            // Lo que le pagaron ya trae lo de sus leads ganados. Quien además atiende por citas las sigue viendo.
            $own = $ctx->businessType() === 'both' ? ['leads', 'first_response_minutes', 'appointments_booked', 'appointments_attended', 'close_rate'] : ['leads', 'first_response_minutes', 'close_rate'];
            $parts = [self::only($this->storeKpis($workspace, $month, $series), ['revenue']), self::only($services, $own)];
        } elseif ($services !== null) {
            $parts[] = $services;
        }
        $applicable = [];
        $metrics = [];
        $seriesKeys = [];
        $points = [];
        $sources = [];
        $available = true;
        foreach ($parts as $part) {
            $available = $available && $part['available'];
            $applicable = [...$applicable, ...array_keys($part['units'])];
            $metrics += $part['metrics'];
            $seriesKeys = [...$seriesKeys, ...$part['series_keys']];
            foreach ($part['series'] as $i => $point) {
                $points[$i] = ($points[$i] ?? []) + $point;
            }
            $sources = [...$sources, ...$part['lead_sources']];
        }
        $definitions = [];
        foreach ($parts as $part) {
            foreach ($part['units'] as $key => $unit) {
                $definitions[$key] = ['unit' => $unit, 'label' => __('home.kpis.'.$key.'.label'), 'help' => __('home.kpis.'.$key.'.help')];
            }
        }

        return [
            'kind' => $type, 'available' => $available, 'period' => $month->toArray(),
            'applicable' => $applicable, 'definitions' => $definitions, 'metrics' => $metrics,
            'series_keys' => $seriesKeys, 'series' => array_values($points), 'lead_sources' => $sources,
        ];
    }

    /**
     * Ventas, pedidos y clientes nuevos y recurrentes de la capa semántica (en caché por la ingesta).
     *
     * @return array{available: bool, units: array<string, string>, metrics: array<string, array{value: float|null, previous: float|null, change_pct: float|null}>, series_keys: list<string>, series: list<array<string, float|string>>, lead_sources: list<array<string, mixed>>}
     */
    private function storeKpis(Workspace $workspace, Period $month, Period $series): array
    {
        $units = ['revenue' => 'money', 'orders' => 'count', 'new_customers' => 'count', 'returning_customers' => 'count'];
        $names = array_keys($units);
        try {
            $totals = $this->metrics->run($workspace, new MetricQuery($names, [], $month));
            $rows = $this->metrics->run($workspace, new MetricQuery($names, ['date'], $series))['rows'];
        } catch (Throwable $e) {
            report($e);

            return ['available' => false, 'units' => $units, 'metrics' => [], 'series_keys' => ['revenue', 'orders'], 'series' => self::fill($series, [], ['revenue', 'orders']), 'lead_sources' => []];
        }
        $metrics = [];
        foreach ($names as $name) {
            $metrics[$name] = self::kpi((float) ($totals['totals'][$name] ?? 0), $totals['compare_totals'] !== null ? (float) ($totals['compare_totals'][$name] ?? 0) : null);
        }

        return ['available' => true, 'units' => $units, 'metrics' => $metrics, 'series_keys' => $names, 'series' => self::fill($series, $rows, $names), 'lead_sources' => []];
    }

    /**
     * Negocio sin tienda: contactos nuevos y de dónde vienen, tiempo de primera respuesta (mediana en minutos), citas
     * agendadas y cumplidas, tasa de cierre (ganados ÷ cerrados del periodo) y valor ganado.
     *
     * @return array{available: bool, units: array<string, string>, metrics: array<string, array{value: float|null, previous: float|null, change_pct: float|null}>, series_keys: list<string>, series: list<array<string, float|string>>, lead_sources: list<array<string, mixed>>}
     */
    private function servicesKpis(Workspace $workspace, Period $month, Period $series): array
    {
        $ws = $workspace->id;
        // Las mismas consultas de los Resultados de servicios (ServicesKpis).
        $now = ServicesKpis::measure($ws, $month);
        $before = $month->compare !== null ? ServicesKpis::measure($ws, $month->compare) : [];
        $metrics = [];
        foreach ($now as $name => $value) {
            $metrics[$name] = self::kpi($value, $before[$name] ?? null);
        }

        return ['available' => true, 'units' => ServicesKpis::UNITS, 'metrics' => $metrics, 'series_keys' => ['leads', 'won_value'],
            'series' => self::fill($series, ServicesKpis::daily($ws, $series), ['leads', 'won_value']), 'lead_sources' => ServicesKpis::origins($ws, $month)];
    }

    /**
     * Esos indicadores de un grupo y nada más.
     *
     * @param  array{available: bool, units: array<string, string>, metrics: array<string, array{value: float|null, previous: float|null, change_pct: float|null}>, series_keys: list<string>, series: list<array<string, float|string>>, lead_sources: list<array<string, mixed>>}  $part
     * @param  list<string>  $keys
     * @return array{available: bool, units: array<string, string>, metrics: array<string, array{value: float|null, previous: float|null, change_pct: float|null}>, series_keys: list<string>, series: list<array<string, float|string>>, lead_sources: list<array<string, mixed>>}
     */
    private static function only(array $part, array $keys): array
    {
        $keep = array_flip($keys);

        return ['units' => array_intersect_key($part['units'], $keep), 'metrics' => array_intersect_key($part['metrics'], $keep), 'series_keys' => array_values(array_intersect($part['series_keys'], $keys)),
            'series' => array_map(fn (array $point): array => array_intersect_key($point, $keep + ['date' => true]), $part['series'])] + $part;
    }

    /** @return array{value: float|null, previous: float|null, change_pct: float|null} */
    private static function kpi(?float $value, ?float $previous): array
    {
        return ['value' => $value, 'previous' => $previous, 'change_pct' => $value !== null && $previous !== null && $previous > 0 ? round(($value - $previous) / $previous * 100, 1) : null];
    }

    /**
     * La serie diaria completa (los días sin datos en 0) con solo las métricas pedidas.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $names
     * @return list<array<string, float|string>>
     */
    private static function fill(Period $period, array $rows, array $names): array
    {
        $byDate = [];
        foreach ($rows as $row) {
            $byDate[substr((string) ($row['date'] ?? ''), 0, 10)] = $row;
        }
        $out = [];
        foreach ($period->buckets() as $date) {
            $point = ['date' => $date];
            foreach ($names as $name) {
                $point[$name] = (float) ($byDate[$date][$name] ?? 0);
            }
            $out[] = $point;
        }

        return $out;
    }

    /** @return list<array{site_id: string, host: string, state: string, causes: list<array<string, mixed>>}> los sitios que no están al día */
    private function healthNotices(Workspace $workspace): array
    {
        $sites = Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->get();
        if ($sites->isEmpty()) {
            return [];
        }
        try {
            $health = $this->health->forSites($workspace, $sites);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($sites as $site) {
            $h = $health[$site->id] ?? null;
            if ($h !== null && $h['state'] !== 'ok') {
                $out[] = ['site_id' => $site->publicId(), 'host' => (string) $site->host, 'state' => $h['state'], 'causes' => $h['causes']];
            }
        }

        return $out;
    }
}
