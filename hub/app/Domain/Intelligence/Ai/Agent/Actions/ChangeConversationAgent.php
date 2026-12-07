<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Cambiar a mano el agente de un chat desde la bandeja (0.23.0, docs/diseno/varios-agentes.md §3.4,
 * `PUT inbox/conversations/{id}/ai-agent`): el chat queda con ese agente lo que resta del ciclo (`ai_routed_at`, así
 * las reglas no lo vuelven a decidir) y deja el evento `agent_changed` `{from, to}` con la persona como actor. No es un
 * traspaso entre agentes: no toca `ai_transfer`.
 */
final class ChangeConversationAgent
{
    /** @param  AgentProfile|null  $to  null = el principal */
    public function handle(Conversation $conversation, ?AgentProfile $to, string $userId): Conversation
    {
        return DB::transaction(function () use ($conversation, $to, $userId): Conversation {
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first() ?? $conversation;
            $fromId = $locked->ai_agent_id;
            $from = $fromId !== null ? AgentProfile::query()->where('workspace_id', $locked->workspace_id)->whereKey($fromId)->value('key') : null;
            $locked->forceFill(['ai_agent_id' => $to?->id, 'ai_routed_at' => now()])->save();
            if ($fromId !== $to?->id) {
                ConversationEvent::record($locked->workspace_id, $locked->id, 'agent_changed', $userId,
                    ['from' => $from !== null ? (string) $from : AgentProfile::MAIN, 'to' => $to->key ?? AgentProfile::MAIN]);
                DB::afterCommit(fn () => event(new InboxUpdated($locked->workspace_id, $locked->publicId(), 'ai_agent', $locked->assignee_id)));
            }

            return $locked;
        });
    }
}
