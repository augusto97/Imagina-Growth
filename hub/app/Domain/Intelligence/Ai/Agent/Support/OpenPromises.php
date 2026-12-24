<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * ¿El cliente espera algo que se le prometió en el chat (0.87.0)? Mientras tanto no se le pregunta «¿Sigues ahí?», no sale un
 * seguimiento automático y el chat no se cierra solo.
 */
final class OpenPromises
{
    public static function in(string $conversationId): bool
    {
        return TeamQuestions::waiting($conversationId) || OrderChecks::waiting($conversationId);
    }

    /**
     * Los chats sin nada pendiente, en la misma consulta que los busca.
     *
     * @template TQuery of Builder<Conversation>|QueryBuilder
     *
     * @param  TQuery  $chats
     * @return TQuery
     */
    public static function without(Builder|QueryBuilder $chats, string $workspaceId): Builder|QueryBuilder
    {
        $chats->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ai_team_questions as tq')->where('tq.workspace_id', $workspaceId)
            ->whereColumn('tq.conversation_id', 'conversations.id')->where(TeamQuestions::open(...)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ai_order_checks as oc')->where('oc.workspace_id', $workspaceId)
                ->whereColumn('oc.conversation_id', 'conversations.id')->where('oc.status', 'pending'));

        return $chats;
    }
}
