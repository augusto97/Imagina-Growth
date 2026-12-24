<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Un solo aviso para quien recibe varios chats de una vez (0.88.0, docs/diseno/equipo-en-orden.md §2.2): «Te asignaron 20 chats», con
 * cuántos clientes esperan, y abre «Mis chats». Si fue uno, el de siempre, con el nombre del cliente. La usan `BulkChats`, los pasos de las
 * respuestas rápidas y los envíos a varios chats, que mueven con `AssignConversation::quietly`.
 */
final class ManyChats
{
    /**
     * @param  array<string, list<string>>  $byUser  los chats que le quedaron a cada persona
     * @param  string  $actor  quien lo hizo: a esa persona no se le avisa
     * @param  string  $key  distingue esta vez de otra
     */
    public static function assigned(Workspace $workspace, array $byUser, string $actor, string $key): void
    {
        unset($byUser[$actor]);
        $many = array_filter($byUser, fn (array $ids): bool => count($ids) > 1);
        $waiting = $many === [] ? [] : WaitingChats::waiting(DB::table('conversations')->where('conversations.workspace_id', $workspace->id), WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id]))
            ->whereIn('conversations.id', array_merge(...array_values($many)))->groupBy('assignee_id')->selectRaw('assignee_id, COUNT(*) AS n')->pluck('n', 'assignee_id')->all();
        foreach ($byUser as $user => $ids) {
            $user = (string) $user;
            if (count($ids) === 1) {
                $chat = Conversation::query()->find($ids[0]);
                if ($chat !== null) {
                    AssignConversation::tell($workspace, $chat, $user);
                }

                continue;
            }
            $wait = (int) ($waiting[$user] ?? 0);
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.assigned_many', group: 'conversations', title: __('Te asignaron :count chats', ['count' => count($ids)]),
                body: $wait > 0 ? trans_choice('{1} Un cliente espera respuesta.|[2,*] :count clientes esperan respuesta.', $wait) : null,
                path: 'bandeja?vista=mios', dedupe: 'inbox-many:'.$key.':to', userIds: [$user],
            ));
        }
    }

    /**
     * Los que pasaron a un equipo donde nadie está disponible: un aviso a todo el equipo.
     *
     * @param  list<string>  $ids
     */
    public static function queued(Workspace $workspace, InboxTeam $team, array $ids, string $key): void
    {
        if (count($ids) === 1) {
            $chat = Conversation::query()->find($ids[0]);
            if ($chat !== null) {
                AssignConversation::tellQueue($workspace, $chat, $team);
            }

            return;
        }
        $members = $ids === [] ? [] : AssignConversation::membersOf($team);
        if ($members !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.team_queue', group: 'conversations', title: __(':count chats esperan en :team', ['count' => count($ids), 'team' => $team->name]),
                body: __('Los toma quien esté disponible.'), path: 'bandeja?vista=por-atender', dedupe: 'inbox-many:'.$key.':team:'.$team->id, userIds: $members,
            ));
        }
    }

    /**
     * Se deshizo: a quienes les habían llegado, para que no busquen unos chats que ya no están ahí.
     *
     * @param  array<string, int>  $byUser  cuántos dejó de tener cada persona
     */
    public static function takenBack(Workspace $workspace, array $byUser, string $actor, string $by, string $key): void
    {
        unset($byUser[$actor]);
        foreach ($byUser as $user => $count) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.passed_on', group: 'conversations',
                title: trans_choice('{1} :by deshizo el cambio: 1 chat ya no está contigo|[2,*] :by deshizo el cambio: :count chats ya no están contigo', $count, ['by' => $by]),
                body: null, path: 'bandeja?vista=mios', dedupe: 'inbox-many:'.$key.':back', userIds: [(string) $user],
            ));
        }
    }
}
