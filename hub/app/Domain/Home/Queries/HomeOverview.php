<?php

declare(strict_types=1);

namespace App\Domain\Home\Queries;

use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Onboarding\Queries\OnboardingState;
use App\Domain\Services\Leads\Assistant\TodayList;
use App\Domain\Services\Queries\ServicesKpis;
use App\Domain\Sites\Health\SiteHealth;
use App\Domain\Sites\Models\Site;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyPotential;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * El Inicio, el tablero del dueño (docs/diseno/rediseno-v2.md §5), en una sola llamada:
 *
 * 1. `money`: el dinero generado del mes y del anterior (MoneyGenerated) con el desglose por estrategia y, desde la 0.29.0,
 *    en sus partes (`parts`: los chats con la IA, el equipo y los leads, automatizaciones, campañas y lo demás).
 * 2. `potential`: con el dinero en cero o bajo, el potencial más grande de una estrategia sin prender.
 * 3. `today`: hasta 5 acciones priorizadas (configuración pendiente, estrategias con problemas, conversaciones sin
 *    responder, contactos por atender, recomendaciones y la estrategia que más podría generar).
 * 4. `strategies`: las activas con su resultado del mes y las 2 o 3 siguientes sugeridas.
 * 5. `kpis`: ventas, pedidos, clientes nuevos y recurrentes del mes (o contactos y clientes ganados en servicios) con
 *    una serie de 30 días para la minigráfica.
 * 6. `health`: los sitios que no están al día (solo si hay alguno).
 *
 * Desde la 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §4), la conversación que vende va primero (HomeConversations):
 * `alerts` (lo que frena ventas), `conversations` (quién espera, lo que hizo la IA hoy, ventas desde conversaciones,
 * el embudo del mes y el tiempo ahorrado), `away` («Mientras no estabas»), `night` («Mientras dormías», 0.33.0: lo que
 * atendió y vendió la IA fuera del horario del equipo), `agent_needs` («Tu agente necesita») y
 * `first_week` («La primera semana de tu agente»). «Para hoy» deja descartar sugerencias por persona (`dismissible`) y
 * las estrategias activas traen el cambio frente al mes anterior. Sin la bandeja en el plan, sin bloques de chats.
 *
 * Lo caro (dinero, KPI, potencial, resultados) va en caché por espacio de trabajo con la versión de la ingesta y la
 * de las estrategias; lo que cambia a cada rato (conversaciones, contactos, recomendaciones, estados) se lee en vivo.
 */
final class HomeOverview
{
    public const TODAY_LIMIT = 5;

    /** Por debajo de esta parte de las ventas, el dinero generado se considera bajo y se muestra el potencial. */
    public const LOW_SHARE_PCT = 2.0;

    private const SEVERITY_PRIORITY = ['critical' => 88, 'warning' => 70, 'opportunity' => 55, 'info' => 30];

    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly StrategyCatalog $catalog,
        private readonly StrategyPotential $potential,
        private readonly MetricQueryRunner $metrics,
        private readonly OnboardingState $onboarding,
        private readonly SiteHealth $health,
        private readonly HomeConversations $conversations,
    ) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, ?User $user): array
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
        $dismissed = DismissTodayItem::active($workspace, $user !== null ? (string) $user->getKey() : null);

        return [
            'workspace' => ['name' => $workspace->name, 'currency' => $currency, 'timezone' => $tz],
            'greeting' => ['name' => $first !== '' ? $first : null],
            'period' => ['key' => 'month', 'from' => $results['month']['from'], 'to' => $results['month']['to']],
            'business_type' => $ctx->businessType(),
            'setup' => $setup,
            'alerts' => $this->conversations->alerts($workspace, $ctx),
            'conversations' => $chats ? $this->conversations->conversations($workspace, $ctx, $tz) : null,
            'away' => $chats ? $this->conversations->away($workspace, $user, $tz) : null,
            'night' => $chats && $ctx->module('ai_agent') ? $this->conversations->night($workspace) : null,
            'agent_needs' => $chats && $ctx->module('ai_agent') ? $this->conversations->agentNeeds() : null,
            'first_week' => $chats && $ctx->module('ai_agent') ? $this->conversations->firstWeek($workspace, $ctx) : null,
            'money' => $money,
            'potential' => $money['low'] ? $this->topPotential($ctx, $potentials) : null,
            'today' => $this->today($workspace, $ctx, $setup, $potentials, $currency, $money['low'], $dismissed),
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
        $ctx = StrategyContext::for($workspace);
        $money = $this->moneyBlock($workspace, $ctx, $this->catalog->results($ctx));
        $dismissed = DismissTodayItem::active($workspace, $user !== null ? (string) $user->getKey() : null);
        // `today()` no usa el resumen del asistente: no hace falta armarlo aquí.
        $items = $this->today($workspace, $ctx, [], $this->potential->forWorkspace($workspace), (string) ($workspace->currency ?: 'COP'), $money['low'], $dismissed);

        return array_values(array_unique(array_filter(array_map(fn (array $item) => is_string($item['strategy'] ?? null) ? $item['strategy'] : null, $items))));
    }

    /**
     * @param  array{month: array{from: string, to: string}, strategies: array<string, array<string, mixed>>, breakdown: list<array<string, mixed>>}  $results
     * @return array<string, mixed>
     */
    private function moneyBlock(Workspace $workspace, StrategyContext $ctx, array $results): array
    {
        [$from, $to] = MoneyGenerated::month($workspace);
        [$prevFrom, $prevTo] = MoneyGenerated::sameStretchLastMonth($workspace);
        $month = MetricQueryRunner::remember($workspace, 'home:money:'.$from->toDateString(), fn () => $this->money->forWorkspace($workspace, $from, $to));
        $previous = MetricQueryRunner::remember($workspace, 'home:money:'.MoneyGenerated::stretchKey($prevFrom, $prevTo), fn () => $this->money->forWorkspace($workspace, $prevFrom, $prevTo));
        $parts = MetricQueryRunner::remember($workspace, 'home:money-parts:'.$from->toDateString(), fn () => $this->money->parts($workspace, $from, $to));
        $total = (float) $month['total'];
        $prev = (float) $previous['total'];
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
            'parts' => self::moneyParts($parts['parts'], $parts['other_modules'] ?? []),
            'daily' => $this->moneyDaily($workspace, $from, $to, $prevFrom),
            'low' => $total <= 0 || $month['share_pct'] < self::LOW_SHARE_PCT,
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
     * «Tu dinero del mes» (0.29.0, R2) en sus partes, con `MoneyGenerated::parts` (la suma es `total`): primero lo de los
     * chats (`chats`, la cifra de `fromConversations`, con la IA, el equipo y los clientes ganados por un chat), después
     * las automatizaciones, las campañas y lo demás, con lo demás por módulo (`other.modules`, 0.59.0).
     *
     * @param  array<string, array{revenue: string, orders: int}>  $parts
     * @param  list<array{key: string, revenue: string, orders: int}>  $otherModules
     * @return array{chats: array{revenue: string, orders: int, ai: array{revenue: string, orders: int}, team: array{revenue: string, orders: int}, leads: array{revenue: string, orders: int}},
     *     flows: array{revenue: string, orders: int}, campaigns: array{revenue: string, orders: int}, other: array{revenue: string, orders: int, modules: list<array{key: string, revenue: string, orders: int}>}}
     */
    private static function moneyParts(array $parts, array $otherModules = []): array
    {
        $chats = ['revenue' => '0.00', 'orders' => 0];
        foreach (['ai', 'team', 'leads'] as $key) {
            $chats = ['revenue' => Decimal::add($chats['revenue'], $parts[$key]['revenue']), 'orders' => $chats['orders'] + $parts[$key]['orders']];
        }

        return [
            'chats' => $chats + ['ai' => $parts['ai'], 'team' => $parts['team'], 'leads' => $parts['leads']],
            'flows' => $parts['flows'],
            'campaigns' => $parts['campaigns'],
            'other' => $parts['other'] + ['modules' => $otherModules],
        ];
    }

    /**
     * La estrategia sin prender con más en juego (por el dinero que recuperaría, lo que hay en juego y los casos).
     *
     * @param  array<string, array<string, mixed>|null>  $potentials
     * @return array<string, mixed>|null
     */
    private function topPotential(StrategyContext $ctx, array $potentials): ?array
    {
        $best = null;
        $bestScore = null;
        foreach (StrategyRegistry::all() as $definition) {
            $p = $definition->potential !== null ? ($potentials[$definition->potential] ?? null) : null;
            if ($p === null || ! $ctx->serves($definition)) {
                continue;
            }
            $status = $this->catalog->evaluate($definition, $ctx)['status'];
            if (! in_array($status, ['available', 'needs_setup', 'paused'], true)) {
                continue;
            }
            $score = [(float) ($p['estimated'] ?? 0), (float) ($p['value'] ?? 0), (int) $p['count']];
            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $best = ['strategy' => $definition->key, 'name' => $this->catalog->texts($definition->key, $ctx)['name'], 'status' => $status] + $p;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $setup
     * @param  array<string, array<string, mixed>|null>  $potentials
     * @param  array<string, true>  $dismissed  lo que la persona descartó (DismissTodayItem)
     * @return list<array<string, mixed>>
     */
    private function today(Workspace $workspace, StrategyContext $ctx, array $setup, array $potentials, string $currency, bool $lowMoney, array $dismissed = []): array
    {
        $items = [];
        // Configuración pendiente: lo que bloquea todo lo demás va primero.
        if (! $ctx->hasSite()) {
            $items[] = $this->item('connect_site', 'setup', 100, ($pending = $ctx->pendingSiteId()) !== null ? 'sitios/st_'.$pending : 'sitios?conectar=1');
        } else {
            $import = $ctx->import();
            if ($import['status'] === 'failed' || $import['status'] === 'paused') {
                $items[] = $this->item('import_failed', 'setup', 90, 'sitios/st_'.$import['site_id']);
            } elseif (in_array($import['status'], ['queued', 'running'], true)) {
                $items[] = $this->item('import_running', 'setup', 40, 'sitios/st_'.$import['site_id'], ['progress' => (int) round(((float) ($import['progress'] ?? 0)) * 100)]);
            }
        }
        if ($ctx->hasSite() && ! $ctx->hasChannel('whatsapp', 'email')) {
            $items[] = $this->item('connect_channel', 'setup', 80, 'canales');
        }
        // Estrategias prendidas con un problema.
        foreach (StrategyRegistry::all() as $definition) {
            $eval = $this->catalog->evaluate($definition, $ctx);
            if ($eval['status'] === 'attention') {
                $problem = $eval['state']->problems[0] ?? 'channel_down';
                $items[] = $this->item('strategy_attention', 'strategy', 95, 'estrategias/'.$definition->key,
                    ['name' => $this->catalog->texts($definition->key, $ctx)['name']], ['strategy' => $definition->key, 'problem' => $problem, 'why' => __('strategies.problems.'.$problem)]);
            }
        }
        // Conversaciones que esperan a una persona, con la misma regla de la tarjeta del Inicio y de la bandeja (0.26.1, E11).
        $waiting = HomeConversations::waitingQuery($workspace->id);
        $count = (clone $waiting)->count();
        if ($count > 0) {
            $oldest = $waiting->min(DB::raw('COALESCE(conversations.awaiting_since, conversations.last_inbound_at)'));
            $items[] = $this->item('reply_conversations', 'conversations', 85, 'bandeja', ['count' => $count], ['count' => $count,
                'since' => $oldest !== null ? CarbonImmutable::parse((string) $oldest, 'UTC')->toIso8601String() : null]);
        }
        // Contactos de servicios por atender hoy (la lista «Hoy» del vendedor).
        if ($ctx->module('services') && DB::table('leads')->where('workspace_id', $workspace->id)->whereNull('won_at')->whereNull('lost_at')->exists()) {
            $counts = app(TodayList::class)->counts($workspace, null);
            $n = (int) ($counts['reply'] ?? 0) + (int) ($counts['first_contact'] ?? 0) + (int) ($counts['task'] ?? 0) + (int) ($counts['next_step'] ?? 0);
            if ($n > 0) {
                // En una tienda, `/hoy` a secas lleva a «Hoy en tu tienda» (0.81.0): estos son los del embudo.
                $items[] = $this->item('contact_leads', 'leads', 82, $ctx->businessType() === 'store' ? 'hoy?ver=embudo' : 'hoy', ['count' => $n], ['count' => $n]);
            }
        }
        // Recomendaciones (hallazgos) abiertas, de la más grave y con más impacto.
        $insights = Insight::query()->whereIn('status', ['new', 'seen'])->get()
            ->sortByDesc(fn (Insight $i) => [Insight::SEVERITY_ORDER[$i->severity] ?? 0, (float) $i->estimated_impact_ws]);
        $shown = 0;
        foreach ($insights as $insight) {
            $action = (array) ($insight->recommended_action ?? []);
            $strategy = match ($action['kind'] ?? null) {
                'activate_flow' => is_string($action['payload']['library_key'] ?? null) ? StrategyRegistry::forFlow($action['payload']['library_key']) : null,
                'activate_strategy' => is_string($action['payload']['strategy_key'] ?? null) ? $action['payload']['strategy_key'] : null,
                default => null,
            };
            // Un hallazgo que pide prender una estrategia que ya está prendida no es para hoy (se resuelve solo en la noche).
            $definition = $strategy !== null ? StrategyRegistry::find($strategy) : null;
            if ($shown >= 3 || ($definition !== null && in_array($this->catalog->evaluate($definition, $ctx)['status'], StrategyCatalog::ON, true))) {
                continue;
            }
            $shown++;
            $impact = $insight->estimated_impact_ws !== null ? (float) $insight->estimated_impact_ws : null;
            $items[] = [
                'kind' => 'insight', 'key' => 'insight:'.$insight->publicId(), 'group' => 'insight',
                'title' => (string) $insight->title,
                'why' => $impact !== null && $impact > 0 ? __('home.today.insight.why', ['amount' => Money::format($impact, $currency)]) : __('home.today.insight.why_plain'),
                'action' => is_string($action['label'] ?? null) ? $action['label'] : __('home.today.insight.action'),
                'to' => $strategy !== null ? 'estrategias/'.$strategy : (is_string($action['to'] ?? null) ? $action['to'] : 'hallazgos'),
                'priority' => (self::SEVERITY_PRIORITY[$insight->severity] ?? 30) + ($impact !== null && $impact > 0 ? 5 : 0),
                'strategy' => $strategy, 'insight_id' => $insight->publicId(), 'severity' => $insight->severity, 'amount' => $impact !== null ? number_format($impact, 2, '.', '') : null,
            ];
        }
        // La estrategia que más podría generar, si todavía no hay dinero generado.
        if ($lowMoney && ($top = $this->topPotential($ctx, $potentials)) !== null && $ctx->hasSite()) {
            $items[] = $this->item('activate_strategy', 'strategy', 65, 'estrategias/'.$top['strategy'], ['name' => $top['name']], ['strategy' => $top['strategy'], 'why' => $top['summary']]);
        }

        // Una sola entrada por estrategia (la de mayor prioridad), en orden de prioridad.
        usort($items, fn (array $a, array $b) => $b['priority'] <=> $a['priority']);
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            $strategy = $item['strategy'] ?? null;
            if (($strategy !== null && isset($seen[$strategy])) || isset($dismissed[$item['key']])) {
                continue;
            }
            $item['dismissible'] = DismissTodayItem::dismissible((string) $item['key']);
            if ($strategy !== null) {
                $seen[$strategy] = true;
            }
            $out[] = $item;
            if (count($out) >= self::TODAY_LIMIT) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, int|string>  $params  marcadores de los textos de `home.today.<kind>`
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function item(string $kind, string $group, int $priority, string $to, array $params = [], array $extra = []): array
    {
        $count = (int) ($params['count'] ?? 1);
        $why = $extra['why'] ?? __('home.today.'.$kind.'.why', $params);
        unset($extra['why']);

        return array_replace([
            'kind' => $kind, 'key' => $kind.(isset($extra['strategy']) ? ':'.$extra['strategy'] : ''), 'group' => $group,
            'title' => trans_choice('home.today.'.$kind.'.title', $count, $params),
            'why' => $why,
            'action' => __('home.today.'.$kind.'.action'),
            'to' => $to,
            'priority' => $priority,
            'strategy' => null,
        ], $extra);
    }

    /**
     * Las activas, de la que más generó este mes a la que menos, con lo del mes anterior y el cambio (0.15.0,
     * investigación de competencia #14).
     *
     * @param  array<string, array<string, mixed>|null>  $potentials
     * @param  array<string, array<string, mixed>>  $results
     * @param  array<string, array<string, mixed>>  $previous  los resultados del mes anterior
     * @return array{active: list<array<string, mixed>>, suggested: list<array<string, mixed>>}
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
        $suggested = [];
        foreach ($this->catalog->suggestions($ctx, 3) as $key) {
            $definition = StrategyRegistry::find($key);
            if ($definition !== null) {
                $suggested[] = $this->catalog->present($definition, $ctx, $potentials, $results, true);
            }
        }

        return ['active' => $active, 'suggested' => $suggested];
    }

    /**
     * «Tu negocio»: los KPI que aplican según el tipo de negocio (`applicable`, en orden, con su unidad y su ayuda en
     * `definitions`): una tienda ve ventas, pedidos y clientes; un negocio sin tienda, contactos, primera respuesta,
     * citas, tasa de cierre y valor ganado (nada de pedidos ni carritos, §11.2); «tienda + servicios», los dos grupos.
     *
     * @return array<string, mixed>
     */
    private function kpis(Workspace $workspace, StrategyContext $ctx, string $tz): array
    {
        $now = CarbonImmutable::now($tz);
        // Contra el mismo tramo del mes anterior (del 1 al mismo día), no contra los días de antes (0.26.1).
        $month = Period::make($tz, $now->startOfMonth()->toDateString(), $now->toDateString(), 'month', 'day');
        $series = Period::make($tz, $now->subDays(29)->toDateString(), $now->toDateString(), 'none', 'day');
        $type = $ctx->businessType();
        $parts = [];
        if ($type === 'store' || $type === 'both') {
            $parts[] = $this->storeKpis($workspace, $month, $series);
        }
        if ($type === 'services' || $type === 'both') {
            $parts[] = MetricQueryRunner::remember($workspace, 'home:kpis:services:'.$now->toDateString(), fn () => $this->servicesKpis($workspace, $month, $series));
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
