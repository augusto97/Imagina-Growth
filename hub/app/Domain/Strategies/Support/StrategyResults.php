<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Support;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentBreakdown;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El resultado del mes de cada estrategia: el dinero que generó según MoneyGenerated (la única consulta del dinero
 * generado: cada pedido una sola vez, en el primer módulo que lo explica), por sus flujos, sus widgets o su módulo;
 * cuántas conversiones tuvo (metas de sus flujos, capturas, reseñas, respuestas, referidos, canjes, citas…) y cuántos
 * mensajes envió. También arma el desglose del dinero generado por estrategia del Inicio. En caché con la versión de
 * la ingesta (MetricQueryRunner::remember) y la de las estrategias.
 *
 * Lo que hizo un módulo por su cuenta solo es de su estrategia mientras estuvo encendida (0.75.0): `$on` trae los tramos
 * de cada una (StrategyCatalog::onStretches) y lo demás va al módulo, así el total sigue siendo el de MoneyGenerated.
 *
 * Una venta que salió de un chat y cuya estrategia estaba apagada es de quien atendió ese chat (0.84.0, auditoría 84 M4): el
 * agente de IA o la bandeja, si estaban encendidos (`owned`). Antes, en un negocio de servicios sin «Responde al instante a
 * cada contacto», Estrategias decía $0 aunque el agente hubiera ganado al cliente.
 *
 * @phpstan-type Stretches array<string, list<array{0: CarbonImmutable|null, 1: CarbonImmutable|null}>>
 * @phpstan-type Sale array{kind: string, id: string, at: string|null, amount: string, module: string, source: string|null, conversation: string|null, contact_id: string|null}
 */
final class StrategyResults
{
    /** Módulo de MoneyGenerated → estrategia (si no hay, va a «otros»). */
    private const MODULE_OWNERS = [
        'referrals' => 'referrals', 'inbox' => 'inbox_assignment', 'recovered_carts' => 'abandoned_cart',
        'leads' => 'service_lead', 'bookings' => 'appointment_reminders', 'quotes' => 'quote_calculator', 'ai_agent' => 'ai_sales_agent',
    ];

    public function __construct(private readonly MoneyGenerated $money) {}

    /** @return list<string> las estrategias que cuentan el dinero de un módulo */
    public static function moduleOwners(): array
    {
        return [...array_values(self::MODULE_OWNERS), 'after_hours'];
    }

    /**
     * @param  Stretches  $on
     * @return array{month: array{from: string, to: string}, strategies: array<string, array{revenue: string, orders: int, conversions: array{kind: string, count: int}|null, messages: int|null}>,
     *     breakdown: list<array{strategy: string|null, bucket: string, revenue: string, orders: int}>}
     */
    public function forMonth(Workspace $workspace, array $on, bool $afterHoursOwnsAgent = false): array
    {
        [$from, $to] = MoneyGenerated::month($workspace);

        return MetricQueryRunner::remember($workspace, self::cacheKey($workspace, $from->toDateString(), $on, $afterHoursOwnsAgent),
            fn () => $this->compute($workspace, $from, $to, $on, $afterHoursOwnsAgent));
    }

    /**
     * Lo mismo para un periodo cualquiera (`from` incluido, `to` excluido, en la zona del espacio de trabajo): lo usa el
     * Resumen de Resultados con el periodo y la comparación de los tableros. `month` lleva el periodo pedido.
     *
     * @param  Stretches  $on
     * @return array{month: array{from: string, to: string}, strategies: array<string, array{revenue: string, orders: int, conversions: array{kind: string, count: int}|null, messages: int|null}>,
     *     breakdown: list<array{strategy: string|null, bucket: string, revenue: string, orders: int}>}
     */
    public function forPeriod(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, array $on, bool $afterHoursOwnsAgent = false): array
    {
        return MetricQueryRunner::remember($workspace, self::cacheKey($workspace, MoneyGenerated::stretchKey($from, $to), $on, $afterHoursOwnsAgent),
            fn () => $this->compute($workspace, $from, $to, $on, $afterHoursOwnsAgent));
    }

    /**
     * Los tramos van en la clave: una estrategia también se prende o se apaga desde la pantalla de su módulo.
     *
     * @param  Stretches  $on
     */
    private static function cacheKey(Workspace $workspace, string $period, array $on, bool $afterHoursOwnsAgent): string
    {
        return 'strategies:results2:'.$period.':'.($afterHoursOwnsAgent ? 'ah' : 'ag').':'.substr(md5((string) json_encode($on)), 0, 12).':'.StrategyCache::version($workspace->id);
    }

    /**
     * Las ventas que forman el dinero de una estrategia en el periodo (0.34.0, revisión de módulos A7: «Ver los pedidos»
     * de «Tus estrategias»): las mismas de MoneyGenerated con la misma regla de dueño que `compute`, así la lista suma
     * lo mismo que la cifra. De la más reciente a la más vieja, hasta `limit`, con el total real.
     *
     * @param  Stretches  $on
     * @return array{rows: list<array{kind: string, id: string, number: string|null, amount: string, at: string|null, by: string, contact_id: string|null, message: string|null, module: string|null, source: string|null}>, total: int}
     */
    public function salesOf(Workspace $workspace, string $strategy, CarbonImmutable $from, CarbonImmutable $to, array $on, bool $afterHoursOwnsAgent = false, int $limit = 100): array
    {
        $mine = [];
        foreach ($this->owned($workspace, $from, $to, $on, $afterHoursOwnsAgent) as [$owner, $sale]) {
            if ($owner === $strategy) {
                $mine[$sale['kind'].':'.$sale['id']] = true;
            }
        }
        $rows = $mine === [] ? [] : array_values(array_filter(
            $this->money->listSales($workspace, $from, $to, 'generated', PHP_INT_MAX)['rows'],
            fn (array $row) => isset($mine[$row['kind'].':'.$row['id']]),
        ));

        return ['rows' => array_slice($rows, 0, max(1, $limit)), 'total' => count($rows)];
    }

    /**
     * Si la venta es de un momento en que la estrategia estuvo encendida.
     *
     * @param  list<array{0: CarbonImmutable|null, 1: CarbonImmutable|null}>  $stretches
     */
    private static function within(array $stretches, ?string $at): bool
    {
        $when = $at !== null ? CarbonImmutable::parse($at) : null;
        foreach ($stretches as [$since, $until]) {
            if ($when !== null ? ($since === null || $when->gte($since)) && ($until === null || $when->lt($until)) : $since === null && $until === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cada venta generada del periodo con la estrategia que la ganó (null si no es de ninguna): la de su automatización, su
     * widget o su módulo mientras estuvo encendida; y si salió de un chat y esa estaba apagada, la de quien lo atendió: el
     * agente si la IA cerró la venta o respondió en un chat de esa persona antes de ganarla, y si no, la bandeja, cada una
     * solo mientras estuvo encendida. De aquí salen la cifra (`compute`) y la lista (`salesOf`): siempre dicen lo mismo.
     *
     * @param  Stretches  $on
     * @return \Generator<int, array{0: string|null, 1: Sale}>
     */
    private function owned(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, array $on, bool $afterHoursOwnsAgent): \Generator
    {
        $owner = $this->owner($workspace, $afterHoursOwnsAgent);
        $loose = [];
        foreach ($this->money->generated($workspace, $from, $to) as $sale) {
            $strategy = $owner($sale['module'], $sale['source']);
            if ($strategy !== null && ! in_array($sale['module'], ['flows', 'widgets'], true) && ! self::within($on[$strategy] ?? [], $sale['at'])) {
                $strategy = null;
            }
            if ($strategy === null && $sale['conversation'] !== null) {
                $loose[] = $sale;

                continue;
            }
            yield [$strategy, $sale];
        }
        if ($loose === []) {
            return;
        }
        $agent = $afterHoursOwnsAgent ? 'after_hours' : self::MODULE_OWNERS['ai_agent'];
        $inbox = self::MODULE_OWNERS['inbox'];
        $attended = self::attendedSince($workspace->id, array_values(array_unique(array_filter(array_map(
            fn (array $sale) => $sale['conversation'] === 'leads' ? (string) $sale['contact_id'] : '', $loose)))));
        foreach ($loose as $sale) {
            $byAi = $sale['conversation'] === 'ai' || ($sale['conversation'] === 'leads' && $sale['at'] !== null
                && isset($attended[(string) $sale['contact_id']]) && $attended[(string) $sale['contact_id']]->lte(CarbonImmutable::parse($sale['at'])));
            $candidates = match (true) {
                $sale['conversation'] === 'ai' => [$agent],     // la cerró la IA: nunca es de la bandeja
                $byAi => [$agent, $inbox],
                default => [$inbox],
            };
            $strategy = null;
            foreach ($candidates as $key) {
                if (self::within($on[$key] ?? [], $sale['at'])) {
                    $strategy = $key;
                    break;
                }
            }
            yield [$strategy, $sale];
        }
    }

    /**
     * Desde cuándo atendió la IA a cada una de estas personas: el primer turno de verdad en alguno de sus chats (los
     * mismos estados que «Chats atendidos por la IA», inteligencia.md §1).
     *
     * @param  list<string>  $contactIds
     * @return array<string, CarbonImmutable>
     */
    private static function attendedSince(string $workspaceId, array $contactIds): array
    {
        $out = [];
        foreach (array_chunk($contactIds, 500) as $chunk) {
            $rows = DB::table('conversations as c')->join('ai_agent_turns as t', fn ($j) => $j->on('t.conversation_id', '=', 'c.id')->on('t.workspace_id', '=', 'c.workspace_id'))
                ->where('c.workspace_id', $workspaceId)->whereIn('c.contact_id', $chunk)->where('t.is_test', false)->whereIn('t.status', AgentBreakdown::ATTENDED)
                ->groupBy('c.contact_id')->selectRaw('c.contact_id AS contact_id, MIN(t.created_at) AS first_at')->get();
            foreach ($rows as $row) {
                $out[(string) $row->contact_id] = CarbonImmutable::parse((string) $row->first_at, 'UTC');
            }
        }

        return $out;
    }

    /**
     * La estrategia dueña de una venta según su módulo y su fuente: el flujo por su plantilla, el widget por su tipo y
     * los demás módulos por MODULE_OWNERS (null si no es de ninguna).
     *
     * @return \Closure(string|null, string|null): (string|null)
     */
    private function owner(Workspace $workspace, bool $afterHoursOwnsAgent): \Closure
    {
        $owners = self::MODULE_OWNERS;
        if ($afterHoursOwnsAgent) {
            $owners['ai_agent'] = 'after_hours';
        }
        $flowKeys = DB::table('flows')->where('workspace_id', $workspace->id)->whereNotNull('template_key')->pluck('template_key', 'id')->map(fn ($k) => (string) $k)->all();
        $widgetKinds = DB::table('onsite_widgets')->where('workspace_id', $workspace->id)->pluck('kind', 'id')->map(fn ($k) => (string) $k)->all();

        return fn (?string $module, ?string $source): ?string => match ($module) {
            null => null,
            'flows' => $source !== null && isset($flowKeys[$source]) ? StrategyRegistry::forFlow($flowKeys[$source]) : null,
            'widgets' => $source !== null && isset($widgetKinds[$source]) ? StrategyRegistry::forWidget($widgetKinds[$source]) : null,
            default => $owners[$module] ?? null,
        };
    }

    /**
     * @param  Stretches  $on
     * @return array{month: array{from: string, to: string}, strategies: array<string, array{revenue: string, orders: int, conversions: array{kind: string, count: int}|null, messages: int|null}>,
     *     breakdown: list<array{strategy: string|null, bucket: string, revenue: string, orders: int}>}
     */
    private function compute(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, array $on, bool $afterHoursOwnsAgent): array
    {
        $ws = $workspace->id;
        $agentOwner = $afterHoursOwnsAgent ? 'after_hours' : self::MODULE_OWNERS['ai_agent'];
        $flowKeys = DB::table('flows')->where('workspace_id', $ws)->whereNotNull('template_key')->pluck('template_key', 'id')->map(fn ($k) => (string) $k)->all();
        $widgetKinds = DB::table('onsite_widgets')->where('workspace_id', $ws)->pluck('kind', 'id')->map(fn ($k) => (string) $k)->all();
        $range = [$from->utc(), $to->utc()];
        $messages = DB::table('messages')->where('workspace_id', $ws)->where('direction', 'out')->whereNotNull('flow_id')
            ->whereBetween('created_at', $range)->whereNotIn('status', ['denied', 'skipped', 'deferred'])
            ->groupBy('flow_id')->selectRaw('flow_id, COUNT(*) AS n')->pluck('n', 'flow_id')->all();
        $goals = DB::table('flow_runs')->where('workspace_id', $ws)->where('exit_reason', 'goal_reached')->where('is_holdout', false)
            ->whereBetween('ended_at', $range)->groupBy('flow_id')->selectRaw('flow_id, COUNT(*) AS n')->pluck('n', 'flow_id')->all();
        $captures = DB::table('widget_captures')->where('workspace_id', $ws)->whereBetween('captured_at', $range)
            ->groupBy('widget_id')->selectRaw('widget_id, COUNT(*) AS n')->pluck('n', 'widget_id')->all();

        // Dinero por estrategia (y por fuente sin estrategia: campañas, afiliados, otras automatizaciones…), en una pasada.
        $money = [];
        $breakdown = [];
        foreach ($this->owned($workspace, $from, $to, $on, $afterHoursOwnsAgent) as [$strategy, $sale]) {
            $sum = ['revenue' => $sale['amount'], 'orders' => 1];
            $bucket = match ($sale['module']) {
                'flows' => 'other_flows', 'widgets' => 'other_widgets', default => $sale['module'],
            };
            if ($strategy !== null) {
                $money[$strategy] = self::plus($money[$strategy] ?? null, $sum);
            }
            $k = $strategy ?? 'other:'.$bucket;   // «referrals» es una estrategia y también un módulo
            $breakdown[$k] = ['strategy' => $strategy, 'bucket' => $breakdown[$k]['bucket'] ?? $bucket]
                + self::plus(isset($breakdown[$k]) ? ['revenue' => $breakdown[$k]['revenue'], 'orders' => $breakdown[$k]['orders']] : null, $sum);
        }

        // Conversiones y mensajes: los de sus flujos y widgets, o los de su módulo.
        $conversions = [];
        $sent = [];
        foreach (StrategyRegistry::all() as $definition) {
            $ids = array_keys(array_filter($flowKeys, fn (string $k) => in_array($k, $definition->flowKeys(), true)));
            if ($ids !== []) {
                $sent[$definition->key] = array_sum(array_map(fn ($id) => (int) ($messages[$id] ?? 0), $ids));
                $conversions[$definition->key] = ['kind' => 'goals', 'count' => array_sum(array_map(fn ($id) => (int) ($goals[$id] ?? 0), $ids))];
            }
            $widgets = array_keys(array_filter($widgetKinds, fn (string $k) => in_array($k, $definition->widgetKinds(), true)));
            if ($widgets !== []) {
                $conversions[$definition->key] = ['kind' => 'captures', 'count' => array_sum(array_map(fn ($id) => (int) ($captures[$id] ?? 0), $widgets))];
            }
        }
        foreach ($this->moduleCounts($ws, $range, $agentOwner) as $strategy => $extra) {
            if (isset($extra['messages'])) {
                $sent[$strategy] = $extra['messages'];
            }
            if (isset($extra['conversions'])) {
                $conversions[$strategy] = $extra['conversions'];
            }
        }

        $results = [];
        foreach (StrategyRegistry::all() as $definition) {
            $key = $definition->key;
            $results[$key] = [
                'revenue' => $money[$key]['revenue'] ?? '0.00',
                'orders' => $money[$key]['orders'] ?? 0,
                'conversions' => $conversions[$key] ?? null,
                'messages' => $sent[$key] ?? null,
            ];
        }
        $list = array_values($breakdown);
        usort($list, fn (array $a, array $b) => (float) $b['revenue'] <=> (float) $a['revenue']);

        return ['month' => ['from' => $from->toDateString(), 'to' => $to->subSecond()->toDateString()], 'strategies' => $results, 'breakdown' => $list];
    }

    /**
     * @param  array{revenue: string, orders: int}|null  $sum
     * @param  array{revenue: string, orders: int}  $add
     * @return array{revenue: string, orders: int}
     */
    private static function plus(?array $sum, array $add): array
    {
        return $sum === null ? $add : ['revenue' => Decimal::add($sum['revenue'], $add['revenue']), 'orders' => $sum['orders'] + $add['orders']];
    }

    /**
     * Conversiones y mensajes de las estrategias que hace su propio módulo (sin flujo del constructor).
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @return array<string, array{messages?: int, conversions?: array{kind: string, count: int}}>
     */
    private function moduleCounts(string $ws, array $range, string $agentOwner): array
    {
        $count = fn (string $table, string $column, ?callable $where = null) => (int) ($where !== null ? $where(DB::table($table)) : DB::table($table))
            ->where($table.'.workspace_id', $ws)->whereBetween($table.'.'.$column, $range)->count();
        $nps = DB::table('survey_definitions')->where('workspace_id', $ws)->where('kind', 'nps')->pluck('id')->all();

        return [
            'review_request' => ['messages' => $count('review_requests', 'sent_at'), 'conversions' => ['kind' => 'reviews', 'count' => $count('reviews', 'created_at', fn ($q) => $q->where('source', 'request'))]],
            'nps' => ['messages' => $count('survey_requests', 'sent_at', fn ($q) => $q->whereIn('survey_id', $nps)), 'conversions' => ['kind' => 'responses', 'count' => $count('survey_responses', 'created_at', fn ($q) => $q->whereIn('survey_id', $nps))]],
            'back_in_stock' => ['messages' => $count('product_watches', 'notified_at')],
            'referrals' => ['conversions' => ['kind' => 'referrals', 'count' => $count('referrals', 'created_at')]],
            'loyalty_points' => ['conversions' => ['kind' => 'redemptions', 'count' => $count('loyalty_ledger', 'created_at', fn ($q) => $q->where('reason', 'redeem'))]],
            $agentOwner => ['messages' => $count('ai_agent_turns', 'created_at', fn ($q) => $q->where('is_test', false))],
            'appointment_reminders' => ['conversions' => ['kind' => 'appointments', 'count' => $count('appointments', 'created_at')]],
            'quote_calculator' => ['conversions' => ['kind' => 'quotes', 'count' => $count('quotes', 'created_at')]],
            'service_lead' => ['conversions' => ['kind' => 'leads', 'count' => $count('leads', 'created_at', fn ($q) => $q->whereIn('origin', ['form', 'whatsapp']))]],
            'chat_qualification' => ['conversions' => ['kind' => 'leads', 'count' => $count('leads', 'created_at', fn ($q) => $q->whereIn('origin', ['whatsapp', 'messenger', 'instagram', 'web_chat']))]],
        ];
    }
}
