<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;

/**
 * Pasar el chat a otro agente (0.23.0, docs/diseno/varios-agentes.md §3.4), cuando el modelo llama `transfer_to_agent`.
 * Con la conversación bloqueada (`lockForUpdate`):
 *
 * 1. Topes contra el ping-pong: nunca al mismo agente; no de vuelta al que acaba de pasarlo por el mismo mensaje; como
 *    mucho `MAX_PER_MESSAGE` traspasos por mensaje del cliente y `MAX_PER_DAY` por chat en 24 h. Pasado un tope devuelve
 *    `loop` y quien llama pasa el chat a una persona (`agent_loop`).
 * 2. Cambia `ai_agent_id`, guarda `ai_transfer` (cifrado: de quién, a quién, motivo, resumen, cuándo y el mensaje) y
 *    `ai_routed_at`, y deja el evento `agent_transferred` `{from, to, reason}` (actor `ai`; el motivo sin correos ni
 *    teléfonos).
 *
 * El turno que pasó el chat termina sin enviar nada (`status = transferred`); el agente nuevo responde el mismo mensaje
 * en el mismo candado del chat (`SalesAgent`).
 */
final class TransferConversationAgent
{
    public const MAX_PER_MESSAGE = 2;

    public const MAX_PER_DAY = 4;

    /**
     * @param  AgentProfile|null  $to  el agente que sigue (null = el principal)
     * @return 'ok'|'loop'
     */
    public function handle(Conversation $conversation, ?Message $inbound, ?AgentProfile $from, ?AgentProfile $to, string $reason, string $summary, AgentTurn $turn): string
    {
        $fromKey = $from->key ?? AgentProfile::MAIN;
        $toKey = $to->key ?? AgentProfile::MAIN;
        if ($fromKey === $toKey) {
            return 'loop';
        }

        return DB::transaction(function () use ($conversation, $inbound, $to, $fromKey, $toKey, $reason, $summary, $turn): string {
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first() ?? $conversation;
            $previous = $inbound !== null
                ? AgentTurn::query()->where('conversation_id', $conversation->id)->where('inbound_message_id', $inbound->id)->where('status', 'transferred')
                    ->where('id', '!=', $turn->id)->orderBy('id')->get(['id', 'ai_agent_id'])
                : collect();
            $today = AgentTurn::query()->where('conversation_id', $conversation->id)->where('status', 'transferred')->where('id', '!=', $turn->id)
                ->where('created_at', '>=', now()->subDay())->count();
            // De vuelta al que acaba de pasarlo por el mismo mensaje: ping-pong.
            $last = $previous->last();
            $back = $last instanceof AgentTurn && $last->ai_agent_id === $to?->id;
            if ($back || $previous->count() >= self::MAX_PER_MESSAGE || $today >= self::MAX_PER_DAY) {
                return 'loop';
            }
            $locked->forceFill([
                'ai_agent_id' => $to?->id,
                'ai_transfer' => ['from' => $fromKey, 'to' => $toKey, 'reason' => $reason, 'summary' => $summary, 'at' => now()->toIso8601String(),
                    'message' => $inbound !== null ? PrefixedId::encode(Message::ID_PREFIX, (string) $inbound->id) : null],
                'ai_routed_at' => now(),
            ])->save();
            $conversation->setRawAttributes($locked->getAttributes(), true);
            ConversationEvent::record($locked->workspace_id, $locked->id, 'agent_transferred', 'ai',
                ['from' => $fromKey, 'to' => $toKey, 'reason' => mb_substr((string) PiiScrubber::scrub($reason), 0, 200)]);
            DB::afterCommit(fn () => event(new InboxUpdated($locked->workspace_id, $locked->publicId(), 'ai_agent', $locked->assignee_id)));

            return 'ok';
        });
    }
}
