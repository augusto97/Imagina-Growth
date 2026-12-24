<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Intelligence\Ai\Agent\Support\OpenPromises;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Los chats en los que no hay nada en camino (en `CloseIdleChats` desde la 0.47.0; aparte y para todos desde la 0.93.0). Al que tiene algo por
 * delante no se le pregunta «¿Sigues ahí?», no se cierra solo ni «lleva» nada: alguien ya se está haciendo cargo.
 *
 * - Lo que la IA le prometió y todavía no le dice (0.87.0, `OpenPromises`).
 * - Un mensaje programado o uno que quien lo escribió todavía puede deshacer (0.78.0 y 0.88.0).
 * - Un «Recuérdame» o un «Posponer» que no ha llegado; con `$firedAfter`, tampoco el que acaba de llegar.
 *
 * Va en SQL, para que esos no ocupen el cupo de una tanda.
 */
final class QuietChats
{
    /**
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $chats  sobre `conversations`
     * @return TQuery
     */
    public static function nothingPlanned(Builder|QueryBuilder $chats, string $workspaceId, ?CarbonInterface $firedAfter = null): Builder|QueryBuilder
    {
        OpenPromises::without($chats, $workspaceId);
        $chats->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('inbox_scheduled_messages as s')->whereColumn('s.conversation_id', 'conversations.id')
            ->where('s.workspace_id', $workspaceId)->whereIn('s.status', ['scheduled', 'sending']))
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('inbox_held_sends as h')->whereColumn('h.conversation_id', 'conversations.id')
                ->where('h.workspace_id', $workspaceId)->whereIn('h.status', ['held', 'releasing']))
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('inbox_reminders as r')->whereColumn('r.conversation_id', 'conversations.id')->where('r.workspace_id', $workspaceId)
                ->where(fn (QueryBuilder $q) => $q->where('r.status', 'pending')
                    ->when($firedAfter !== null, fn (QueryBuilder $q) => $q->orWhere(fn (QueryBuilder $q) => $q->where('r.status', 'done')->where('r.fired_at', '>', $firedAfter)))));

        return $chats;
    }
}
