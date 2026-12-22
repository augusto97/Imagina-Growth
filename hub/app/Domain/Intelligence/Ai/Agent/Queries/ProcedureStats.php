<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Queries;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use Illuminate\Support\Facades\DB;

/**
 * Lo que logró cada procedimiento (0.17.0, «Desempeño» y la lista de procedimientos): en los chats reales de los últimos
 * días que lo abrieron (`validation.procedures` de cada turno), cuántos chats, en cuántos la IA pasó el chat a una persona
 * y cuántas ventas salieron de los carritos que armó el agente en esos chats. Nunca cuenta la prueba del panel.
 */
final class ProcedureStats
{
    /**
     * @return array<string, array{chats: int, handoffs: int, orders: int, revenue: string}> clave del procedimiento → cifras
     */
    public static function for(string $workspaceId, int $days = 30): array
    {
        $from = now()->subDays($days)->startOfDay();
        $byKey = [];
        $turns = AgentTurn::query()->where('workspace_id', $workspaceId)->where('is_test', false)->where('created_at', '>=', $from)
            ->whereNotNull('conversation_id')->where('validation', 'like', '%"procedures"%')->get(['id', 'conversation_id', 'validation']);
        foreach ($turns as $turn) {
            foreach ((array) (((array) ($turn->validation ?? []))['procedures'] ?? []) as $p) {
                $key = is_array($p) ? (string) ($p['key'] ?? '') : '';
                if ($key !== '') {
                    $byKey[$key][(string) $turn->conversation_id] = true;
                }
            }
        }
        if ($byKey === []) {
            return [];
        }
        $conversations = array_values(array_unique(array_merge(...array_map('array_keys', array_values($byKey)))));
        $handed = array_flip(array_map('strval', array_merge(
            ConversationEvent::query()->whereIn('conversation_id', $conversations)->where('kind', 'handoff')->where('actor', 'ai')
                ->where('created_at', '>=', $from)->distinct()->pluck('conversation_id')->all(),
            AgentTurn::query()->where('workspace_id', $workspaceId)->where('is_test', false)->where('created_at', '>=', $from)
                ->whereIn('conversation_id', $conversations)->where('status', 'handoff')->distinct()->pluck('conversation_id')->all(),
        )));
        $sales = [];
        $rows = DB::table('ai_agent_turns as t')->join('carts as c', 'c.id', '=', 't.cart_id')->join('orders as o', 'o.id', '=', 'c.recovered_order_id')
            ->where('t.workspace_id', $workspaceId)->where('t.is_test', false)->where('t.created_at', '>=', $from)->whereIn('t.conversation_id', $conversations)
            ->where('o.status', '<>', 'trash')->select('t.conversation_id', 'o.id as order_id', 'o.total_ws')->distinct()->get();
        foreach ($rows as $row) {
            $id = (string) $row->conversation_id;
            $sales[$id]['orders'] = ($sales[$id]['orders'] ?? 0) + 1;
            $sales[$id]['revenue'] = ($sales[$id]['revenue'] ?? 0.0) + (float) $row->total_ws;
        }
        $out = [];
        foreach ($byKey as $key => $ids) {
            $orders = 0;
            $revenue = 0.0;
            $handoffs = 0;
            foreach (array_keys($ids) as $id) {
                $handoffs += isset($handed[$id]) ? 1 : 0;
                $orders += $sales[$id]['orders'] ?? 0;
                $revenue += $sales[$id]['revenue'] ?? 0.0;
            }
            $out[(string) $key] = ['chats' => count($ids), 'handoffs' => $handoffs, 'orders' => $orders, 'revenue' => number_format($revenue, 2, '.', '')];
        }

        return $out;
    }
}
