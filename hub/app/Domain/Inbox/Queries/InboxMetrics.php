<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\ConversationEvent;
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
 * primera respuesta (del inicio del ciclo a la primera respuesta humana),
 * resolución (del inicio del ciclo al cierre), conversaciones y mensajes por
 * agente, ventas cerradas en un chat y traspasos de la IA.
 *
 * Las ventas (0.26.1, E10) salen de `MoneyGenerated` (**la** consulta del dinero): los pedidos pagados en la ventana que
 * cerró la IA (`sales.ai`, la misma regla de «La cerró la IA» del Inicio y del estudio del agente) o el equipo desde la
 * bandeja (clic en un enlace que mandó una persona, repartido por quien lo mandó), cada uno una sola vez.
 */
final class InboxMetrics
{
    public function __construct(private readonly MoneyGenerated $money) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, int $days): array
    {
        $from = now()->subDays($days)->startOfDay();
        // Sin las conversaciones de familia, amigos, equipo o proveedores (lote 0.4.2): no son atención a clientes.
        $events = ConversationEvent::query()->where('created_at', '>=', $from)
            ->whereNotIn('conversation_id', Conversation::query()->whereIn('contact_id', ContactRelationship::nonBusinessIds())->select('id'))->get();
        $byKind = $events->groupBy('kind');
        $first = self::seconds($byKind->get('first_response'), 'seconds');
        $resolution = self::seconds(($byKind->get('status') ?? collect())->filter(fn (ConversationEvent $e) => ($e->data['to'] ?? null) === 'closed'), 'resolution_seconds');

        // Ventas cerradas en un chat (0.26.1, E10): las de la IA y las del equipo, con la regla de `MoneyGenerated`; las del
        // equipo, por quien mandó el enlace.
        $sold = array_values(array_filter($this->money->listSales($workspace, CarbonImmutable::instance($from), CarbonImmutable::now()->addSecond(), 'conversations', PHP_INT_MAX)['rows'],
            fn (array $row) => $row['kind'] === 'order' && in_array($row['by'], ['ai', 'team'], true)));
        $authors = self::authors($workspace->id, array_values(array_filter(array_map(fn (array $row) => $row['by'] === 'team' ? $row['message'] : null, $sold))));
        $total = ['orders' => 0, 'revenue' => '0.00'];
        $ai = ['revenue' => '0.00', 'orders' => 0];
        $salesBy = [];
        foreach ($sold as $row) {
            $total = ['orders' => $total['orders'] + 1, 'revenue' => Decimal::add($total['revenue'], $row['amount'])];
            if ($row['by'] === 'ai') {
                $ai = ['revenue' => Decimal::add($ai['revenue'], $row['amount']), 'orders' => $ai['orders'] + 1];

                continue;
            }
            $actor = $authors[(string) $row['message']] ?? 'unknown';
            $salesBy[$actor] ??= ['orders' => 0, 'revenue' => '0.00'];
            $salesBy[$actor]['orders']++;
            $salesBy[$actor]['revenue'] = Decimal::add($salesBy[$actor]['revenue'], $row['amount']);
        }

        $agents = AssignConversation::agents($workspace->id);
        $names = User::query()->whereIn('id', $agents)->pluck('name', 'id')->all();
        $rows = [];
        foreach ($agents as $userId) {
            $mine = $events->where('actor', $userId);
            $assigned = ($byKind->get('assigned') ?? collect())->filter(fn (ConversationEvent $e) => ($e->data['user'] ?? null) === PrefixedId::encode(User::ID_PREFIX, $userId));
            $rows[] = [
                'id' => PrefixedId::encode(User::ID_PREFIX, $userId),
                'name' => (string) ($names[$userId] ?? ''),
                'conversations' => $assigned->pluck('conversation_id')->merge($mine->where('kind', 'message')->pluck('conversation_id'))->unique()->count(),
                'messages' => $mine->where('kind', 'message')->count(),
                'resolved' => $mine->where('kind', 'status')->filter(fn (ConversationEvent $e) => ($e->data['to'] ?? null) === 'closed')->count(),
                'first_response' => self::seconds($mine->where('kind', 'first_response'), 'seconds'),
                'orders' => $salesBy[$userId]['orders'] ?? 0,
                'revenue' => $salesBy[$userId]['revenue'] ?? '0.00',
            ];
        }
        usort($rows, fn ($a, $b) => [$b['orders'], $b['messages']] <=> [$a['orders'], $a['messages']]);

        $aiTurns = Schema::hasTable('ai_agent_turns') ? DB::table('ai_agent_turns')->where('workspace_id', $workspace->id)->where('created_at', '>=', $from)
            ->selectRaw("COUNT(*) AS total, SUM(status = 'handoff') AS handoffs, SUM(status = 'replied') AS replied")->first() : null;
        $aiTotal = (int) ($aiTurns->total ?? 0);

        return [
            'days' => $days,
            'opened' => ($byKind->get('opened') ?? collect())->count(),
            'resolved' => ($byKind->get('status') ?? collect())->filter(fn (ConversationEvent $e) => ($e->data['to'] ?? null) === 'closed')->count(),
            'first_response' => $first,
            'resolution' => $resolution,
            'sales' => ['orders' => $total['orders'], 'revenue' => $total['revenue'], 'ai' => $ai],
            'ai' => [
                'turns' => $aiTotal,
                'replied' => (int) ($aiTurns->replied ?? 0),
                'handoffs' => ($byKind->get('handoff') ?? collect())->where('actor', 'ai')->count(),
                'handoff_rate' => $aiTotal > 0 ? round((int) ($aiTurns->handoffs ?? 0) / $aiTotal, 4) : null,
                'messages' => ($byKind->get('message') ?? collect())->where('actor', 'ai')->count(),
            ],
            'agents' => $rows,
            // Llamadas de WhatsApp (0.35.0): recibidas, contestadas, perdidas y tiempos por persona y día; null si no se ofrecen.
            'calls' => CallStats::offered($workspace, CarbonImmutable::instance($from), CarbonImmutable::now()->addSecond()),
        ];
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
            foreach (DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'message')
                ->whereIn('data->message', $public)->get(['actor', 'data']) as $e) {
                $id = PrefixedId::decode(Message::ID_PREFIX, (string) (json_decode((string) $e->data, true)['message'] ?? ''));
                if ($id !== null) {
                    $out[$id] = (string) $e->actor;
                }
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, ConversationEvent>|null  $events
     * @return array{count: int, avg: int|null, median: int|null}
     */
    private static function seconds(?Collection $events, string $key): array
    {
        $values = ($events ?? collect())->map(fn (ConversationEvent $e) => $e->data[$key] ?? null)->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v)->sort()->values();
        $n = $values->count();
        if ($n === 0) {
            return ['count' => 0, 'avg' => null, 'median' => null];
        }
        $median = $n % 2 === 1 ? $values[intdiv($n, 2)] : intdiv($values[$n / 2 - 1] + $values[$n / 2], 2);

        return ['count' => $n, 'avg' => (int) round((float) $values->avg()), 'median' => (int) $median];
    }
}
