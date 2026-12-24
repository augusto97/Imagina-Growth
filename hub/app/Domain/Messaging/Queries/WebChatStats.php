<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Queries;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Messaging\Channels\Drivers\WebChatDriver;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Los resultados del chat de la web (0.26.0, docs/diseno/chat-web.md §7.6): lo que ve el dueño en «Resultados» del
 * widget `web_chat`, en lugar de las vistas y los envíos de un popup. Todo sale de la cuenta del chat del sitio del widget
 * (o de todos los sitios si el widget no tiene uno): `messages.payload` va cifrado y no se puede filtrar por widget.
 *
 * - **Chats:** conversaciones con al menos un mensaje del visitante en el periodo.
 * - **Solo la IA / con tu equipo:** de esos chats, los que nadie del equipo respondió, ni se pasaron a una persona, ni terminaron en un
 *   caso (0.94.0), y los que respondió el equipo (un mensaje con actor persona en `conversation_events`).
 * - **Traspasos, datos dejados:** chats con un evento `handoff` o `contact_details` en el periodo.
 * - **Calificaciones:** eventos `visitor_rating` del periodo (1 a 5), con el promedio y el porcentaje de 4 y 5.
 * - **Ventas:** pedidos pagados del periodo atribuidos a un mensaje de estos chats o hechos con un carrito que armó la IA
 *   en uno de ellos, en la moneda del espacio de trabajo.
 *
 * Siempre filtra por `workspace_id` (consultas con `DB::table`, sin el alcance global de los modelos).
 */
final class WebChatStats
{
    /**
     * @return array{range: array{from: string, to: string}, totals: array<string, int|float|string|null>, daily: list<array{date: string, chats: int}>}
     */
    public function detail(Workspace $workspace, OnsiteWidget $widget, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ws = $workspace->id;
        $accounts = DB::table('channel_accounts')->where('workspace_id', $ws)->where('provider', WebChatDriver::PROVIDER)
            ->when($widget->site_id !== null, fn ($q) => $q->where('external_id', $widget->site_id))->pluck('id')->map(fn ($v) => (string) $v)->values()->all();
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');

        $firsts = $accounts === [] ? collect() : DB::table('messages')->where('workspace_id', $ws)->where('direction', 'in')
            ->whereIn('channel_account_id', $accounts)->whereNotNull('conversation_id')
            ->where('created_at', '>=', $from->utc())->where('created_at', '<=', $to->utc())
            ->groupBy('conversation_id')->selectRaw('conversation_id, MIN(created_at) AS first_at')->get();
        $chats = $firsts->pluck('conversation_id')->map(fn ($v) => (string) $v)->values()->all();

        $events = $chats === [] ? collect() : DB::table('conversation_events')->where('workspace_id', $ws)
            ->whereIn('conversation_id', $chats)->whereIn('kind', ['message', 'handoff', 'contact_details'])
            ->where('created_at', '>=', $from->utc())->where('created_at', '<=', $to->utc())
            ->get(['conversation_id', 'kind', 'actor']);
        $team = $events->filter(fn ($e) => $e->kind === 'message' && ChatActor::isTeam((string) $e->actor))->pluck('conversation_id')->unique();
        $handoffs = $events->where('kind', 'handoff')->pluck('conversation_id')->unique();
        $contacts = $events->where('kind', 'contact_details')->pluck('conversation_id')->unique();
        $cases = $chats === [] ? collect() : SupportCase::withoutWorkspaceScope()->where('workspace_id', $ws)->endedChat($from, $to)->pluck('conversation_id');
        $aiOnly = count(array_diff($chats, $team->merge($handoffs)->merge($cases)->unique()->all()));

        $all = $accounts === [] ? collect([]) : DB::table('conversations')->where('workspace_id', $ws)->whereIn('channel_account_id', $accounts)->pluck('id')->map(fn ($v) => (string) $v)->values();
        $scores = $all->isEmpty() ? [] : DB::table('conversation_events')->where('workspace_id', $ws)->where('kind', 'visitor_rating')
            ->whereIn('conversation_id', $all->all())->where('created_at', '>=', $from->utc())->where('created_at', '<=', $to->utc())
            ->pluck('data')->map(fn ($d) => (int) ((json_decode((string) $d, true) ?: [])['score'] ?? 0))->filter(fn (int $s) => $s >= 1 && $s <= 5)->values()->all();

        [$orders, $revenue] = $this->sales($ws, $accounts, $all->all(), $from, $to);
        $count = count($chats);

        return [
            'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'totals' => [
                'chats' => $count,
                'ai_only' => $aiOnly,
                'with_team' => $team->count(),
                'handoffs' => $handoffs->count(),
                'contacts' => $contacts->count(),
                'ai_rate' => $count > 0 ? round($aiOnly / $count, 4) : null,
                'contact_rate' => $count > 0 ? round($contacts->count() / $count, 4) : null,
                'ratings' => count($scores),
                'rating_avg' => $scores !== [] ? round(array_sum($scores) / count($scores), 2) : null,
                'rating_happy' => $scores !== [] ? round(count(array_filter($scores, fn (int $s) => $s >= 4)) / count($scores), 4) : null,
                'orders' => $orders,
                'revenue' => $revenue,
            ],
            'daily' => self::daily($firsts->pluck('first_at')->values()->all(), $from, $to, $tz),
        ];
    }

    /**
     * @param  array<int, string>  $accounts
     * @param  array<int, string>  $conversations
     * @return array{0: int, 1: string}
     */
    private function sales(string $ws, array $accounts, array $conversations, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($accounts === []) {
            return [0, '0.00'];
        }
        $fromCarts = $conversations === [] ? [] : DB::table('carts as c')
            ->join('ai_agent_turns as t', fn ($j) => $j->on('t.cart_id', '=', 'c.id')->where('t.workspace_id', '=', $ws))
            ->where('c.workspace_id', $ws)->whereIn('t.conversation_id', $conversations)->where('t.is_test', false)
            ->selectRaw('COALESCE(c.recovered_order_id, c.order_id) AS oid')->pluck('oid')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all();

        $rows = DB::table('orders as o')->leftJoin('messages as m', fn ($j) => $j->on('m.id', '=', 'o.attributed_message_id')->where('m.workspace_id', '=', $ws))
            ->where('o.workspace_id', $ws)->where('o.is_paid', true)->whereNotIn('o.status', ['cancelled', 'failed', 'refunded'])
            ->where('o.paid_at', '>=', $from->utc())->where('o.paid_at', '<=', $to->utc())
            ->where(fn ($q) => $q->whereIn('m.channel_account_id', $accounts)->when($fromCarts !== [], fn ($q) => $q->orWhereIn('o.id', $fromCarts)))
            ->get(['o.id', 'o.total_ws']);
        $total = '0.00';
        foreach ($rows as $row) {
            $total = Decimal::add($total, Decimal::of((string) ($row->total_ws ?? '0')));
        }

        return [$rows->count(), $total];
    }

    /**
     * Chats por día (el día del primer mensaje del periodo, en la zona del negocio), con los días sin chats en cero.
     *
     * @param  array<int, mixed>  $firsts
     * @return list<array{date: string, chats: int}>
     */
    private static function daily(array $firsts, CarbonImmutable $from, CarbonImmutable $to, string $tz): array
    {
        $byDay = [];
        foreach ($firsts as $at) {
            $day = CarbonImmutable::parse((string) $at, 'UTC')->setTimezone($tz)->toDateString();
            $byDay[$day] = ($byDay[$day] ?? 0) + 1;
        }
        $out = [];
        $day = $from->setTimezone($tz)->startOfDay();
        $last = $to->setTimezone($tz)->startOfDay();
        for ($i = 0; $day->lessThanOrEqualTo($last) && $i < 400; $i++, $day = $day->addDay()) {
            $out[] = ['date' => $day->toDateString(), 'chats' => $byDay[$day->toDateString()] ?? 0];
        }

        return $out;
    }
}
