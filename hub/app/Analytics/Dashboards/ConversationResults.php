<?php

declare(strict_types=1);

namespace App\Analytics\Dashboards;

use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Queries\ConversationQuality;
use App\Domain\Messaging\Calls\Queries\CallStats;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Ventas desde conversaciones» arriba de Resultados (0.29.0, R1; la métrica que guía, docs/estrategia.md §5): lo que se
 * vendió por los chats en el periodo de los tableros, partido en lo que cerró la IA, lo que cerró el equipo y los clientes
 * ganados por un chat, frente al periodo de comparación; el embudo (chats → con respuesta → con enlace o carrito → venta)
 * y la nota promedio de los chats calificados (la de «Desempeño»).
 *
 * El dinero sale **solo** de `MoneyGenerated::fromConversations` (la misma cifra del Inicio y de sus hojas de detalle con
 * el mismo periodo). El embudo cuenta chats, no personas, con los mensajes del periodo:
 *
 * - `chats`: los que recibieron un mensaje del cliente (sin el historial importado ni los ecos de la app de WhatsApp; la
 *   regla de `ChatResults::customerMessages`, la misma de los informes).
 * - `replied`: de esos, los que tuvieron una respuesta en el chat (la IA, el equipo o la app de WhatsApp Business).
 * - `linked`: de esos, los que recibieron un enlace rastreado desde el chat o un carrito que armó la IA.
 * - `bought`: las ventas desde conversaciones (pedidos y leads ganados).
 *
 * `state` dice qué mostrar sin chats: `connect` (sin un canal de chat), `agent_off` (con canal y el agente apagado),
 * `quiet` (todo listo y nadie escribió en el periodo) o `live`. Sin la bandeja en el plan no hay bloque (null).
 */
final class ConversationResults
{
    public function __construct(private readonly MoneyGenerated $money, private readonly ConversationQuality $quality) {}

    /** @return array<string, mixed>|null */
    public function handle(Workspace $workspace, Period $period): ?array
    {
        $ctx = StrategyContext::for($workspace);
        if (! $ctx->module('inbox')) {
            return null;
        }
        $now = $this->money->fromConversations($workspace, $period->from, $period->to);
        $before = $period->compare !== null ? $this->money->fromConversations($workspace, $period->compare->from, $period->compare->to) : null;
        $total = (float) $now['total'];
        $previous = $before !== null ? (float) $before['total'] : null;
        $funnel = $this->funnel($workspace->id, $period->from, $period->to) + ['bought' => $now['orders']];

        return [
            'state' => $this->state($workspace, $ctx, $funnel['chats'] > 0 || $now['orders'] > 0),
            'total' => $total,
            'orders' => $now['orders'],
            'ai' => ['revenue' => (float) $now['ai']['revenue'], 'orders' => $now['ai']['orders']],
            'team' => ['revenue' => (float) $now['team']['revenue'], 'orders' => $now['team']['orders']],
            'leads' => ['revenue' => (float) $now['leads']['revenue'], 'orders' => $now['leads']['orders']],
            'share_pct' => $now['share_pct'],
            'window_days' => $now['window_days'],
            'previous' => $before === null ? null : ['total' => $previous, 'orders' => $before['orders']],
            'change_pct' => $previous !== null && $previous > 0 ? round(($total - $previous) / $previous * 100, 1) : null,
            'funnel' => $funnel,
            'quality' => $this->quality->average($workspace->id, $period->from->utc(), $period->to->utc()),
            // Llamadas de WhatsApp del periodo (0.35.0): null si no se ofrecen. Sus ventas ya están en el total (las del chat).
            'calls' => CallStats::offered($workspace, $period->from, $period->to),
        ];
    }

    private function state(Workspace $workspace, StrategyContext $ctx, bool $any): string
    {
        if ($any) {
            return 'live';
        }
        if (! $ctx->hasChannel('whatsapp', 'messenger', 'instagram', 'web')) {
            return 'connect';
        }
        $settings = AgentSettings::current($workspace->id);

        return $ctx->module('ai_agent') && (! $settings->enabled || $settings->default_mode === 'off') ? 'agent_off' : 'quiet';
    }

    /** @return array{chats: int, replied: int, linked: int} */
    private function funnel(string $workspaceId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $steps = self::funnelChats($workspaceId, $from, $to);

        return array_map(fn (Builder $q): int => (int) DB::query()->fromSub($q, 'x')->distinct()->count('conversation_id'), $steps);
    }

    /**
     * Los chats de cada paso del embudo, como consultas de `conversation_id` (con repetidos): la cifra de Resultados y la
     * hoja que la abre (0.33.0, R6: `home/detail` con fechas) salen de aquí. Un chat del periodo es el de **los** mensajes
     * del cliente de `ChatResults::customerMessages` (la misma regla de los informes y de «Pregúntale a tus datos»).
     *
     * @return array{chats: Builder, replied: Builder, linked: Builder}
     */
    public static function funnelChats(string $workspaceId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $chats = fn (): Builder => ChatResults::customerMessages($workspaceId, $from, $to)->select('conversation_id');
        $out = fn (): Builder => DB::table('messages')->where('workspace_id', $workspaceId)->where('direction', 'out')
            ->whereNotNull('conversation_id')->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc());
        // La bienvenida y la ausencia que salen solas (`AutoReply`) no son una respuesta: el chat sigue esperando.
        $sent = fn (): Builder => $out()->whereIn('source_type', ['inbox', BusinessAppMessages::ECHO])->whereNotIn('status', ['failed', 'denied', 'skipped'])
            ->where(fn (Builder $q) => $q->whereNull('idempotency_key')->orWhere('idempotency_key', 'not like', AutoReply::KEY_PREFIX.'%'));
        $linked = $sent()->where('source_type', 'inbox')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('tracked_links as l')->where('l.workspace_id', $workspaceId)->whereColumn('l.message_id', 'messages.id'))
            ->select('conversation_id')
            ->union(DB::table('ai_agent_turns')->where('workspace_id', $workspaceId)->where('is_test', false)->whereNotNull('cart_id')->whereNotNull('conversation_id')
                ->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc())->select('conversation_id'));

        return [
            'chats' => $chats(),
            'replied' => $sent()->whereIn('conversation_id', $chats())->select('conversation_id'),
            'linked' => DB::query()->fromSub($linked, 'l')->whereIn('conversation_id', $chats())->select('conversation_id'),
        ];
    }
}
