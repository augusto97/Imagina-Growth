<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Qué chats son de un problema (0.93.0): para verlos en la lista y para responderles a todos. */
final class IncidentChats
{
    /** A cuántos se les responde de una vez. Más que a los 50 de una respuesta rápida: todos escribieron por lo mismo y esperan. */
    public const MAX = 200;

    /** Lo que cabe en «Responderles a todos». */
    public const TEXT_MAX = 1000;

    /**
     * «Ver los chats»: justo esos, y de esos los que cada quien puede ver (la lista ya viene con esa regla).
     *
     * @param  Builder<Conversation>  $query
     */
    public static function filter(Builder $query, mixed $publicId): void
    {
        $id = is_string($publicId) && $publicId !== '' ? PrefixedId::decode(ChatIncident::ID_PREFIX, $publicId) : null;
        if ($id !== null) {
            $query->whereIn('id', self::of($id));
        } elseif (is_string($publicId) && $publicId !== '') {
            $query->whereRaw('1 = 0');
        }
    }

    public static function of(string $incidentId): QueryBuilder
    {
        // El problema es del negocio de ahora: el modelo ya lo comprueba.
        return DB::table('chat_incident_chats')->whereIn('incident_id', ChatIncident::query()->whereKey($incidentId)->select('id'))->select('conversation_id');
    }

    /**
     * Los chats de un problema que esa persona puede ver, el que escribió de último primero, con quien los lleva ahora.
     *
     * @return array<string, string|null> id público → `users.id` o null
     */
    public static function latest(string $incidentId, string $userId, bool $seesAll): array
    {
        $chats = app(InboxQuery::class)->visible(Conversation::query(), $userId, $seesAll)->whereIn('id', self::of($incidentId))
            ->orderByDesc('last_inbound_at')->orderByDesc('id')->limit(self::MAX)->get(['id', 'workspace_id', 'assignee_id']);

        return $chats->mapWithKeys(fn (Conversation $c): array => [$c->publicId() => $c->assignee_id])->all();
    }

    /**
     * De estos chats, los que esperan una respuesta del negocio a ese problema: nadie del equipo les ha escrito desde la última vez que escribieron
     * por eso. Que la IA les haya contestado algo no cuenta: lo que esperan es la solución.
     *
     * @param  list<string>  $chats
     * @return list<string>
     */
    public static function waiting(string $incidentId, array $chats): array
    {
        if ($chats === []) {
            return [];
        }
        $wrote = DB::table('chat_incident_chats')->whereIn('incident_id', ChatIncident::query()->whereKey($incidentId)->select('id'))->whereIn('conversation_id', $chats)
            ->groupBy('conversation_id')->selectRaw('conversation_id, MAX(wrote_at) AS wrote_at');
        $answered = TeamStepsIn::byPeople(Message::query()->joinSub($wrote, 'wrote', 'wrote.conversation_id', '=', 'messages.conversation_id')
            ->whereIn('messages.conversation_id', $chats)->where('messages.direction', 'out')->whereColumn('messages.created_at', '>', 'wrote.wrote_at'))->distinct()->pluck('messages.conversation_id')->map(strval(...))->all();

        return array_values(array_diff(array_map(strval(...), (clone $wrote)->pluck('conversation_id')->all()), $answered));
    }
}
