<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Models\ConversationMention;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Builder;

/**
 * **Quién puede abrir un chat** (0.88.0, docs/diseno/equipo-en-orden.md §3). La única regla: la usan la lista, el chat y sus archivos
 * (`Premium\InboxAccess`), la búsqueda, los avisos (`InboxAlerts::canSee`) y las llamadas (`CallRinging`).
 *
 * - **Lo lleva** (`own`, `carries`): todos los chats, si su rol los ve todos; si no, los suyos y los que esperan sin dueño en la cola de
 *   uno de sus equipos. Es lo que cuenta como trabajo de esa persona y lo único con lo que puede **cambiar** el chat.
 * - **Lo puede abrir** (`scope`, `allows`): lo anterior y, por 30 días, los chats donde la nombraron con «@» en una nota
 *   (`ConversationMention`): para leerlos, dejar notas y responder. No le abre nada más de esa persona.
 *
 * Ninguna consulta por fila: los chats donde la nombraron salen de una sola consulta por petición. Quien no usa la bandeja (o ya no es
 * del equipo) no pasa de la puerta del permiso, `ws.useInbox`, y además pierde sus nombramientos (`ConversationMention::endFor`).
 */
final class ChatAccess
{
    /** Con más chats que estos, van como subconsulta y no como lista. */
    private const LIST = 1000;

    /**
     * Los chats que lleva.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public static function own(Builder $query, string $userId, bool $seesAll): Builder
    {
        return $seesAll ? $query : $query->where(fn (Builder $w) => self::ownRows($w, $userId));
    }

    /**
     * Los chats que puede abrir: los que lleva y donde la nombraron.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public static function scope(Builder $query, string $userId, bool $seesAll): Builder
    {
        if ($seesAll || ConversationMention::chatsOf($userId) === []) {
            return self::own($query, $userId, $seesAll);
        }

        return $query->where(fn (Builder $w) => self::ownRows($w, $userId)->orWhere(fn (Builder $x) => self::named($x, $userId)));
    }

    /**
     * Los chats donde la nombraron y todavía puede abrir (la vista «Te nombraron»), los lleve o no.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public static function named(Builder $query, string $userId): Builder
    {
        $chats = array_keys(ConversationMention::chatsOf($userId));

        return $query->whereIn($query->getModel()->getQualifiedKeyName(), count($chats) <= self::LIST ? $chats : ConversationMention::active($userId)->select('conversation_id'));
    }

    /** ¿Lo lleva? Lo de `own`, para un chat que ya se tiene. */
    public static function carries(Conversation $c, string $userId, bool $seesAll): bool
    {
        return $seesAll || $c->assignee_id === $userId
            || ($c->assignee_id === null && $c->team_id !== null && in_array($c->team_id, InboxTeam::idsOf($userId), true));
    }

    /** ¿Alguien con ese rol lo puede abrir? */
    public static function allows(WorkspaceRole $role, string $userId, Conversation $c): bool
    {
        return $role->can('useInbox') && ($role->can('viewAllContacts') || self::among($c, [$userId]) !== []);
    }

    /**
     * De estas personas (las que no ven todos los chats), cuáles pueden abrir este: dos consultas como mucho, sean cuantas sean.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public static function among(Conversation $c, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $can = $c->assignee_id !== null ? [$c->assignee_id]
            : ($c->team_id !== null ? (InboxTeam::query()->where('workspace_id', $c->workspace_id)->find($c->team_id)?->members() ?? []) : []);
        $rest = array_values(array_diff($userIds, $can));
        if ($rest !== []) {
            $can = [...$can, ...ConversationMention::query()->where('workspace_id', $c->workspace_id)->where('conversation_id', $c->id)
                ->whereIn('user_id', $rest)->where('expires_at', '>', now())->pluck('user_id')->map(fn ($id): string => (string) $id)->all()];
        }

        return array_values(array_intersect($userIds, $can));
    }

    /**
     * De estos chats, en cuáles la nombraron y todavía vale: en qué nota (la última), quién y cuándo, hasta cuándo puede abrirlo, si ya
     * lo vio y si entra **solo** por eso (`guest`: no lo lleva). Una consulta para todos, y otra por los nombres si hay alguno.
     *
     * @param  iterable<Conversation>  $chats
     * @return array<string, array{note: string, by: string|null, at: string|null, until: string|null, seen: bool, guest: bool}> por `conversations.id`
     */
    public static function mentions(iterable $chats, string $userId, bool $seesAll): array
    {
        $named = ConversationMention::chatsOf($userId);
        $mine = [];
        foreach ($named === [] ? [] : $chats as $c) {
            if (isset($named[$c->id])) {
                $mine[$c->id] = $c;
            }
        }
        if ($mine === []) {
            return [];
        }
        $rows = ConversationMention::active($userId)->whereIn('conversation_id', array_keys($mine))->orderByDesc('created_at')->orderByDesc('id')->get();
        $names = User::query()->whereIn('id', $rows->pluck('mentioned_by')->filter()->unique()->values()->all())->pluck('name', 'id');
        $out = [];
        foreach ($rows->groupBy('conversation_id') as $chat => $all) {
            $last = $all->firstOrFail();
            $out[(string) $chat] = [
                'note' => PrefixedId::encode(ConversationNote::ID_PREFIX, $last->note_id),
                'by' => $last->mentioned_by !== null && isset($names[$last->mentioned_by]) ? (string) $names[$last->mentioned_by] : null,
                'at' => $last->created_at?->toIso8601String(),
                'until' => $all->max('expires_at')?->toIso8601String(),
                'seen' => $all->every(fn (ConversationMention $m): bool => $m->seen_at !== null),
                'guest' => ! self::carries($mine[$chat], $userId, $seesAll),
            ];
        }

        return $out;
    }

    /**
     * @param  Builder<Conversation>  $w
     * @return Builder<Conversation>
     */
    private static function ownRows(Builder $w, string $userId): Builder
    {
        // Equipos (0.39.0): además de los suyos, los chats sin dueño en la cola de sus equipos, para tomarlos.
        $teams = InboxTeam::idsOf($userId);

        return $w->where('assignee_id', $userId)
            ->when($teams !== [], fn (Builder $x) => $x->orWhere(fn (Builder $y) => $y->whereNull('assignee_id')->whereIn('team_id', $teams)));
    }
}
