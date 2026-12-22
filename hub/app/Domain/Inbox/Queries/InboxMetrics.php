<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Messaging\Calls\Queries\CallStats;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Métricas de la bandeja (M11) en una ventana de días, desde `conversation_events`:
 * primera respuesta de una persona, resolución (del inicio del ciclo al cierre),
 * conversaciones y mensajes por agente, ventas cerradas en un chat y traspasos
 * de la IA.
 *
 * La primera respuesta (0.76.0, `ResponseClock`) es lo que esperó el cliente a una persona: desde su mensaje sin respuesta o
 * desde que la IA pasó el chat. La de la IA va aparte (`ai.first_response`) y, por persona, se cuenta desde que el chat fue
 * suyo y dentro del horario de atención (`own_seconds`).
 *
 * Las ventas (0.26.1, E10) salen de `MoneyGenerated` (**la** consulta del dinero): los pedidos pagados en la ventana que
 * cerró la IA (`sales.ai`, la misma regla de «La cerró la IA» del Inicio y del estudio del agente) o el equipo desde la
 * bandeja (clic en un enlace que mandó una persona, repartido por quien lo mandó), cada uno una sola vez.
 *
 * Atención medible (0.47.0): por persona, las horas conectadas (`ConnectedTime`), la calificación de los clientes
 * (`visitor_rating` con su `user`: la encuesta de WhatsApp, Messenger e Instagram y la del chat de la web) y cuántas
 * esperas pasaron el tiempo máximo (`response_late`); en total, la calificación (también la de los chats que atendió
 * solo la IA) y el tiempo máximo.
 */
final class InboxMetrics
{
    public function __construct(private readonly MoneyGenerated $money) {}

    /**
     * Con `$from` y `$to` (0.81.0, `to` excluido), las fechas que eligió la persona; sin ellas, los últimos `$days` días.
     *
     * @return array<string, mixed>
     */
    public function handle(Workspace $workspace, int $days, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $from = ($from ?? CarbonImmutable::now()->subDays($days)->startOfDay())->utc();
        $to = ($to ?? CarbonImmutable::now()->addSecond())->utc();
        // Sin las conversaciones de familia, amigos, equipo o proveedores (lote 0.4.2): no son atención a clientes. Se
        // cuenta en SQL por tipo y autor (índice `(workspace_id, kind, created_at)`): nunca se traen los eventos enteros.
        $base = fn (string ...$kinds) => ConversationEvent::query()->whereIn('kind', $kinds)->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereNotIn('conversation_id', Conversation::query()->whereIn('contact_id', ContactRelationship::nonBusinessIds())->select('id'))->toBase();
        /** @var array<string, array<string, int>> $byActor */
        $byActor = [];
        foreach ($base('opened', 'message', 'handoff')->selectRaw('kind, actor, COUNT(*) AS n')->groupBy('kind', 'actor')->get() as $r) {
            $byActor[(string) $r->kind][(string) $r->actor] = (int) $r->n;
        }
        $closed = $base('status')->whereRaw("JSON_VALUE(data, '$.to') = 'closed'")->get(['actor', DB::raw("JSON_VALUE(data, '$.resolution_seconds') AS v")]);
        $replies = $base('first_response')->get(['actor', DB::raw("JSON_VALUE(data, '$.seconds') AS v"),
            DB::raw("COALESCE(JSON_VALUE(data, '$.own_seconds'), JSON_VALUE(data, '$.seconds')) AS own")]);
        // Las de una persona: sin las de la IA ni las automáticas (0.76.0).
        $firsts = $replies->whereNotIn('actor', ResponseClock::NOT_PEOPLE);
        $resolution = self::seconds($closed);

        // Ventas cerradas en un chat (0.26.1, E10): las de la IA y las del equipo (por quien mandó el enlace).
        ['total' => $total, 'ai' => $ai, 'by' => $salesBy] = $this->salesByPerson($workspace, $from, $to);

        $team = AssignConversation::agents($workspace->id);
        // Quien ya no está en el equipo sale en el periodo en que sí atendió (0.81.0): escribió, respondió, cerró o vendió.
        $agents = array_values(array_unique([...$team, ...array_filter(array_map('strval', [...array_keys($byActor['message'] ?? []),
            ...$closed->pluck('actor')->all(), ...$firsts->pluck('actor')->all(), ...array_keys($salesBy)]), PrefixedId::isUlid(...))]));
        $names = User::query()->whereIn('id', $agents)->pluck('name', 'id')->all();
        // Chats de cada persona: los que se le asignaron o en los que escribió, cada uno una vez (pares distintos, no eventos).
        $chats = [];
        foreach ($base('message')->whereIn('actor', $agents)->distinct()->get(['actor AS who', 'conversation_id']) as $r) {
            $chats[(string) $r->who][(string) $r->conversation_id] = true;
        }
        $encoded = array_map(fn (string $id) => PrefixedId::encode(User::ID_PREFIX, $id), $agents);
        foreach ($base('assigned')->whereIn(DB::raw("JSON_VALUE(data, '$.user')"), $encoded)->distinct()->get([DB::raw("JSON_VALUE(data, '$.user') AS who"), 'conversation_id']) as $r) {
            $id = PrefixedId::decode(User::ID_PREFIX, (string) $r->who);
            if ($id !== null) {
                $chats[$id][(string) $r->conversation_id] = true;
            }
        }
        // Atención medible (0.47.0): horas conectadas, calificaciones de los clientes y chats que pasaron el tiempo máximo.
        $connected = ConnectedTime::byUser($workspace->id, $agents, $from, $to->min(CarbonImmutable::now()));
        $ratings = $base('visitor_rating')->get([DB::raw("JSON_VALUE(data, '$.score') AS v"), DB::raw("JSON_VALUE(data, '$.user') AS who"), DB::raw("JSON_VALUE(data, '$.ai') AS ai")]);
        $late = $base('response_late')->get([DB::raw("JSON_VALUE(data, '$.user') AS who")]);
        $rows = [];
        foreach ($agents as $userId) {
            $who = PrefixedId::encode(User::ID_PREFIX, $userId);
            $rows[] = [
                'id' => $who,
                'name' => (string) ($names[$userId] ?? __('Alguien que ya no está')),
                'gone' => ! in_array($userId, $team, true),
                'conversations' => count($chats[$userId] ?? []),
                'messages' => $byActor['message'][$userId] ?? 0,
                'resolved' => $closed->where('actor', $userId)->count(),
                'first_response' => self::seconds($firsts->where('actor', $userId), 'own'),
                'orders' => $salesBy[$userId]['orders'] ?? 0,
                'revenue' => $salesBy[$userId]['revenue'] ?? '0.00',
                'connected_seconds' => $connected[$userId] ?? 0,
                'rating' => self::rating($ratings->where('who', $who)),
                'late' => $late->where('who', $who)->count(),
            ];
        }
        usort($rows, fn ($a, $b) => [$b['orders'], $b['messages']] <=> [$a['orders'], $a['messages']]);

        $aiTurns = Schema::hasTable('ai_agent_turns') ? DB::table('ai_agent_turns')->where('workspace_id', $workspace->id)->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw("COUNT(*) AS total, SUM(status = 'handoff') AS handoffs, SUM(status = 'replied') AS replied")->first() : null;
        $aiTotal = (int) ($aiTurns->total ?? 0);
        $service = ServiceLevel::of($workspace)['response'];

        return [
            'days' => $days,
            'opened' => array_sum($byActor['opened'] ?? []),
            'resolved' => $closed->count(),
            'first_response' => self::seconds($firsts),
            'resolution' => $resolution,
            'sales' => ['orders' => $total['orders'], 'revenue' => $total['revenue'], 'ai' => $ai],
            'ai' => [
                'turns' => $aiTotal,
                'replied' => (int) ($aiTurns->replied ?? 0),
                'handoffs' => $byActor['handoff']['ai'] ?? 0,
                'handoff_rate' => $aiTotal > 0 ? round((int) ($aiTurns->handoffs ?? 0) / $aiTotal, 4) : null,
                'messages' => $byActor['message']['ai'] ?? 0,
                'first_response' => self::seconds($replies->where('actor', 'ai')),
            ],
            'agents' => $rows,
            // Calificación de los clientes (0.47.0): todas, y las de los chats que atendió solo la IA.
            'rating' => self::rating($ratings) + ['ai' => self::rating($ratings->filter(fn (\stdClass $r) => in_array((string) ($r->ai ?? ''), ['true', '1'], true)))],
            // Tiempo máximo de respuesta (0.47.0, `ServiceLevel`): cuántas esperas lo pasaron en la ventana.
            'service' => ['enabled' => $service['enabled'], 'minutes' => $service['minutes'], 'late' => $late->count()],
            // Llamadas de WhatsApp (0.35.0): recibidas, contestadas, perdidas y tiempos por persona y día; null si no se ofrecen.
            'calls' => CallStats::offered($workspace, $from, $to),
        ];
    }

    /**
     * Las ventas cerradas en un chat entre `from` y `to`, con la regla de `MoneyGenerated`: en total, las de la IA y las del
     * equipo por quien mandó el enlace (el ID interno de la persona; `unknown` si no se sabe). También las usa el informe del
     * equipo de ventas (`SalesTeamReport`, 0.54.0).
     *
     * @return array{total: array{orders: int, revenue: string}, ai: array{revenue: string, orders: int}, by: array<string, array{orders: int, revenue: string}>}
     */
    public function salesByPerson(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sold = array_values(array_filter($this->money->listSales($workspace, $from, $to, 'conversations', PHP_INT_MAX)['rows'],
            fn (array $row) => $row['kind'] === 'order' && in_array($row['by'], ['ai', 'team'], true)));
        $authors = self::authors($workspace->id, array_values(array_filter(array_map(fn (array $row) => $row['by'] === 'team' ? $row['message'] : null, $sold))));
        $total = ['orders' => 0, 'revenue' => '0.00'];
        $ai = ['revenue' => '0.00', 'orders' => 0];
        $by = [];
        foreach ($sold as $row) {
            $total = ['orders' => $total['orders'] + 1, 'revenue' => Decimal::add($total['revenue'], $row['amount'])];
            if ($row['by'] === 'ai') {
                $ai = ['revenue' => Decimal::add($ai['revenue'], $row['amount']), 'orders' => $ai['orders'] + 1];

                continue;
            }
            $actor = $authors[(string) $row['message']] ?? 'unknown';
            $by[$actor] ??= ['orders' => 0, 'revenue' => '0.00'];
            $by[$actor]['orders']++;
            $by[$actor]['revenue'] = Decimal::add($by[$actor]['revenue'], $row['amount']);
        }

        return ['total' => $total, 'ai' => $ai, 'by' => $by];
    }

    /**
     * Quién mandó cada mensaje de la bandeja (el actor de su evento `message`: el ID interno de la persona).
     *
     * @param  list<string>  $ids  IDs internos de mensajes
     * @return array<string, string>
     */
    private static function authors(string $workspaceId, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $public = array_map(fn (string $id) => PrefixedId::encode(Message::ID_PREFIX, $id), $chunk);
            // `message_id` es la columna virtual con `data.message` (índice `(workspace_id, message_id)`).
            foreach (DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'message')
                ->whereIn('message_id', $public)->get(['actor', 'message_id']) as $e) {
                $id = PrefixedId::decode(Message::ID_PREFIX, (string) $e->message_id);
                if ($id !== null) {
                    $out[$id] = (string) $e->actor;
                }
            }
        }

        return $out;
    }

    /**
     * Cuántas calificaciones (1 a 5), el promedio con un decimal y la parte de 4 y 5 (como `WebChatStats`).
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return array{count: int, avg: float|null, good_pct: float|null}
     */
    private static function rating(Collection $rows): array
    {
        $values = $rows->map(fn (\stdClass $r) => $r->v ?? null)->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v)->values();
        $n = $values->count();

        return $n === 0 ? ['count' => 0, 'avg' => null, 'good_pct' => null]
            : ['count' => $n, 'avg' => round((float) $values->avg(), 1), 'good_pct' => round($values->filter(fn (int $v) => $v >= 4)->count() / $n, 4)];
    }

    /**
     * Cuenta, promedio y mediana de los segundos (`v` u otra columna: el valor del JSON del evento leído en SQL).
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return array{count: int, avg: int|null, median: int|null}
     */
    private static function seconds(Collection $rows, string $column = 'v'): array
    {
        $values = $rows->map(fn (\stdClass $r) => $r->{$column} ?? null)->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v)->sort()->values();
        $n = $values->count();
        if ($n === 0) {
            return ['count' => 0, 'avg' => null, 'median' => null];
        }
        $median = $n % 2 === 1 ? $values[intdiv($n, 2)] : intdiv($values[$n / 2 - 1] + $values[$n / 2], 2);

        return ['count' => $n, 'avg' => (int) round((float) $values->avg()), 'median' => (int) $median];
    }
}
