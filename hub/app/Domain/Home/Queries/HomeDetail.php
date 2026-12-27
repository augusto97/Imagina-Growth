<?php

declare(strict_types=1);

namespace App\Domain\Home\Queries;

use App\Analytics\Dashboards\ConversationResults;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Home\Support\NightShift;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Abrir cada número» del Inicio (0.15.0, investigación de competencia #2): los chats o las ventas que forman una cifra,
 * hasta 100, de lo más reciente a lo más viejo, con el total real. Las cifras de chats se abren con la bandeja y las de
 * dinero con el perfil del cliente (y su último chat, si tiene).
 *
 * - Chats: `waiting` (esperan a una persona), `chats` (escribieron este mes), `attended`, `resolved_alone` y `ended_in_case` (0.94.0, los que
 *   terminaron en un caso) (de la IA); `replied` y `linked`, los pasos del embudo de Resultados (con respuesta y con enlace o carrito, 0.33.0).
 * - Ventas: `conversation_sales`, `ai_sales`, `team_sales` y `lead_sales` (desde conversaciones) y `generated` (todo el
 *   dinero que generó la plataforma). `strategy_sales` con `strategy` (0.34.0, A7): las que forman el dinero de una
 *   estrategia («Ver los pedidos» de «Tus estrategias»), con la misma regla de dueño que su cifra.
 *   `sales` (0.76.0): todas las ventas del negocio, las de la cifra «Ventas», con cuánto vino de pedidos, de cobros (por
 *   enlace o anotados, también los pagos de un lead que ganó un pago, 0.85.0) y de clientes que el equipo marcó como ganados (`parts`).
 * - Periodo: `month` (el mes en curso), `today`, `away` («Mientras no estabas», desde la visita anterior), `night`
 *   («Mientras dormías», el último tramo fuera del horario del equipo, 0.33.0, R10) o `range` (0.33.0, R6: las fechas de
 *   Resultados, `from` y `to` en Y-m-d con el día final incluido). Con `range` los chats salen del embudo de Resultados
 *   (`ConversationResults::funnelChats`) para que la hoja cuente lo mismo que la cifra. `last7`, `last30` y `last90` (0.94.0): lo del informe
 *   del agente, desde donde él cuenta (`AgentPerformance::since`).
 */
final class HomeDetail
{
    public const LIMIT = 100;

    public const CHAT_METRICS = ['waiting', 'chats', 'attended', 'resolved_alone', 'ended_in_case', 'replied', 'linked'];

    /** Desde la 0.29.0 (R2) también cada parte de «Tu dinero del mes»: automatizaciones, campañas y lo demás. */
    public const SALES_METRICS = ['conversation_sales', 'ai_sales', 'team_sales', 'lead_sales', 'generated', 'flow_sales', 'campaign_sales', 'other_sales', 'strategy_sales', 'sales'];

    public const PERIODS = ['month', 'today', 'away', 'night', 'range', 'last7', 'last30', 'last90'];

    private const SALES_SCOPE = ['conversation_sales' => 'conversations', 'ai_sales' => 'ai', 'team_sales' => 'team', 'lead_sales' => 'leads', 'generated' => 'generated',
        'flow_sales' => 'flows', 'campaign_sales' => 'campaigns', 'other_sales' => 'other', 'sales' => 'sales'];

    public function __construct(private readonly MoneyGenerated $money, private readonly AgentPerformance $performance, private readonly StrategyCatalog $strategies) {}

    /**
     * @param  array{from: string, to: string}|null  $range  con `range`: las fechas de Resultados (Y-m-d, la final incluida)
     * @return array<string, mixed>
     */
    public function handle(Workspace $workspace, User $user, string $metric, string $period, bool $showNames, ?array $range = null, ?string $strategy = null): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        [$from, $to] = $period === 'range' && $range !== null ? self::range($tz, $range) : $this->period($workspace, $user, $period, $tz);
        $base = ['metric' => $metric, 'period' => $period, 'from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'currency' => (string) ($workspace->currency ?: 'COP')];

        if (in_array($metric, self::CHAT_METRICS, true)) {
            return $base + ['kind' => 'conversations'] + $this->conversations($workspace, $metric, $from, $to, $period === 'range');
        }
        $list = $metric === 'strategy_sales'
            ? $this->strategies->salesOf(StrategyContext::for($workspace), (string) $strategy, $from, $to, self::LIMIT)
            : $this->money->listSales($workspace, $from, $to, self::SALES_SCOPE[$metric] ?? 'conversations', $metric === 'sales' ? PHP_INT_MAX : self::LIMIT);
        $parts = $metric === 'sales' ? ['parts' => self::salesParts($list['rows'])] : [];
        $list['rows'] = array_slice($list['rows'], 0, self::LIMIT);
        $contactIds = array_values(array_unique(array_filter(array_map(fn (array $r) => $r['contact_id'], $list['rows']))));
        $names = $showNames ? HomeConversations::contactNames($contactIds) : [];
        $chats = $this->lastConversations($workspace->id, $contactIds);
        $rows = [];
        foreach ($list['rows'] as $row) {
            $contact = $row['contact_id'];
            $rows[] = [
                'kind' => $row['kind'],
                'id' => match ($row['kind']) {
                    'lead' => Lead::ID_PREFIX, 'charge' => PaymentLink::ID_PREFIX, default => Order::ID_PREFIX,
                }.'_'.$row['id'],
                'number' => $row['number'],
                'amount' => $row['amount'],
                'at' => $row['at'],
                'by' => $row['by'],
                'contact' => $contact !== null ? ['id' => Contact::ID_PREFIX.'_'.$contact, 'name' => $showNames ? ($names[$contact] ?? __('Sin nombre')) : null] : null,
                'conversation_id' => $contact !== null && isset($chats[$contact]) ? Conversation::ID_PREFIX.'_'.$chats[$contact] : null,
            ];
        }

        return $base + ['kind' => 'sales', 'total' => $list['total'], 'rows' => $rows] + $parts + ($metric === 'strategy_sales' ? ['strategy' => $strategy] : []);
    }

    /**
     * De qué está hecha la cifra «Ventas»: pedidos, cobros y clientes que el equipo marcó como ganados (solo lo que hubo).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{kind: string, total: string, count: int}>
     */
    private static function salesParts(array $rows): array
    {
        $parts = [];
        foreach (['order', 'charge', 'lead'] as $kind) {
            $some = array_filter($rows, fn (array $r) => $r['kind'] === $kind);
            if ($some !== []) {
                $parts[] = ['kind' => $kind, 'total' => array_reduce($some, fn (string $sum, array $r) => Decimal::add($sum, (string) $r['amount']), '0.00'), 'count' => count($some)];
            }
        }

        return $parts;
    }

    /**
     * Las fechas de Resultados como las lee el tablero (`Period::make`): del inicio del primer día al inicio del día
     * siguiente al último, en la zona del espacio de trabajo.
     *
     * @param  array{from: string, to: string}  $range
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function range(string $tz, array $range): array
    {
        $period = Period::make($tz, $range['from'], $range['to'], 'none');

        return [$period->from, $period->to];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function period(Workspace $workspace, User $user, string $period, string $tz): array
    {
        $now = CarbonImmutable::now($tz);
        if ($period === 'today') {
            return [$now->startOfDay(), $now->addSecond()];
        }
        if (str_starts_with($period, 'last')) {
            return [AgentPerformance::since((int) substr($period, 4)), $now->addSecond()];
        }
        if ($period === 'night') {
            $window = NightShift::window($workspace, $now);

            return $window !== null ? [$window['from'], $window['to']] : [$now->startOfDay(), $now->addSecond()];
        }
        if ($period === 'away') {
            $away = DB::table('onboarding_user_states')->where('workspace_id', $workspace->id)->where('user_id', $user->getKey())->value('away_from');

            return [$away !== null ? CarbonImmutable::parse((string) $away, 'UTC')->setTimezone($tz) : $now->startOfDay(), $now->addSecond()];
        }

        return MoneyGenerated::month($workspace);
    }

    /** @return array{total: int, rows: list<array<string, mixed>>} */
    private function conversations(Workspace $workspace, string $metric, CarbonImmutable $from, CarbonImmutable $to, bool $results): array
    {
        // Con la columna de la tabla: la consulta se une después con `channel_accounts`, que también tiene `workspace_id`.
        $chats = fn () => DB::table('conversations')->where('conversations.workspace_id', $workspace->id);
        $query = match ($metric) {
            'waiting' => HomeConversations::waitingQuery($workspace->id),
            'replied', 'linked' => $chats()->whereIn('conversations.id', ConversationResults::funnelChats($workspace->id, $from, $to)[$metric]),
            'chats' => $results
                ? $chats()->whereIn('conversations.id', ConversationResults::funnelChats($workspace->id, $from, $to)['chats'])
                : $chats()->where('conversations.last_inbound_at', '>=', $from->utc()),
            default => $chats()->whereIn('conversations.id', $this->performance->conversations($from, $to)[['attended' => 'attended', 'resolved_alone' => 'alone', 'ended_in_case' => 'cases'][$metric]]),
        };
        $total = (clone $query)->count();
        // Lo que la IA le pregunta al equipo (0.87.0) se dice en su fila; entre los que esperan, va primero.
        $asking = WaitingChats::asking([$workspace->id]);
        if ($metric === 'waiting') {
            WaitingChats::askingFirst($query, $asking);
        }
        $rows = $query->leftJoin('channel_accounts as a', 'a.id', '=', 'conversations.channel_account_id')
            ->orderByDesc('conversations.last_message_at')->limit(self::LIMIT)
            ->select(['conversations.id', 'conversations.contact_id', 'conversations.status', 'conversations.ai_hold', 'conversations.last_message_at', 'a.channel'])
            ->selectRaw(($metric === 'waiting' ? WaitingChats::sinceSql() : WaitingChats::clockSql()).' AS since')->get();
        $asks = WaitingChats::askingAmong($asking, array_values($rows->map(fn ($r) => (string) $r->id)->all()));
        $names = HomeConversations::contactNames($rows->pluck('contact_id')->filter()->map(fn ($v) => (string) $v)->values()->all());
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => Conversation::ID_PREFIX.'_'.$row->id,
                'name' => $names[(string) $row->contact_id] ?? __('Sin nombre'),
                'channel' => $row->channel !== null ? (string) $row->channel : null,
                'status' => (string) $row->status,
                'handoff' => $row->ai_hold === 'handoff',
                'asks' => in_array((string) $row->id, $asks, true),
                'at' => HomeConversations::iso($row->last_message_at),
                'waiting_since' => HomeConversations::iso($row->since),
            ];
        }

        return ['total' => $total, 'rows' => $out];
    }

    /**
     * El chat más reciente de cada contacto (para abrir la conversación desde una venta).
     *
     * @param  list<string>  $contactIds
     * @return array<string, string>
     */
    private function lastConversations(string $workspaceId, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('conversations')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)->orderBy('last_message_at')->get(['id', 'contact_id']) as $row) {
            $out[(string) $row->contact_id] = (string) $row->id;
        }

        return $out;
    }
}
