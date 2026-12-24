<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\ConversationMention;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\NoteMentions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Una nota interna que nombra a compañeros o equipos con «@» (0.88.0, docs/diseno/equipo-en-orden.md §3). A cada persona:
 *
 * - le llega **un** aviso (campana, celular y los canales que eligió en «Mis avisos») que abre el chat en esa nota, aunque la nombren a
 *   ella y a su equipo. A quien escribe la nota no se le avisa ni se le cuenta nada;
 * - le queda abierto ese chat por `ConversationMention::DAYS` días (`Support\ChatAccess`). El chat no cambia de dueño.
 */
final class MentionInNote
{
    public const NOTICE = 'conversation.mentioned';

    /** Cuánto de la nota va en el aviso. */
    private const EXCERPT = 160;

    public function __construct(private readonly UpdateConversation $update) {}

    /**
     * @param  list<string>  $picked  a quién se eligió en la lista (`usr_…`, `itm_…`)
     * @return array{note: ConversationNote, told: list<string>, which: list<string>} a quiénes se les avisó, como quedó escrito, y los
     *                                                                                nombres que son de más de uno y no se sabe de cuál
     */
    public function handle(Conversation $c, string $body, string $userId, array $picked = []): array
    {
        $names = NoteMentions::read($c->workspace_id, trim($body), $picked);
        [$people, $told] = $this->reach($c, $names['found'], $userId);
        $note = DB::transaction(function () use ($c, $body, $userId, $names, $people): ConversationNote {
            $note = $this->update->note($c, $body, $userId, false, $names['found']);
            foreach ($people as $person => $team) {
                ConversationMention::query()->create(['workspace_id' => $c->workspace_id, 'conversation_id' => $c->id, 'note_id' => $note->id, 'user_id' => $person,
                    'mentioned_by' => $userId, 'team_id' => $team, 'expires_at' => now()->addDays(ConversationMention::DAYS)]);
            }

            return $note;
        });
        if ($people !== []) {
            $this->tell($c, $note, $userId, $people);
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'mention', $c->assignee_id));
        }

        return ['note' => $note, 'told' => $told, 'which' => $names['which']];
    }

    /** Ya vio el chat donde la nombraron: el número de «Te nombraron» baja y su aviso de la campana queda leído. */
    public function seen(Conversation $c, string $userId): void
    {
        ConversationMention::active($userId)->where('conversation_id', $c->id)->whereNull('seen_at')->update(['seen_at' => now(), 'updated_at' => now()]);
        Notice::query()->where('user_id', $userId)->whereNull('read_at')->where('kind', self::NOTICE)
            ->where('subject_type', 'conversation')->where('subject_id', $c->id)->update(['read_at' => now()]);
    }

    /**
     * A quiénes les llega, una vez cada una: a las que nombraron y a las de los equipos que atienden la bandeja, sin quien escribe.
     *
     * @param  list<array{label: string, user?: string, team?: string}>  $found
     * @return array{0: array<string, string|null>, 1: list<string>} persona → el equipo por el que le llega (null: la nombraron a ella), y
     *                                                               los nombres que sí le llegan a alguien, como quedaron escritos
     */
    private function reach(Conversation $c, array $found, string $userId): array
    {
        $people = [];
        $told = [];
        foreach ($found as $m) {
            if (isset($m['user']) && $m['user'] !== $userId) {
                $people[$m['user']] = null;
                $told[] = $m['label'];
            }
        }
        $labels = array_column(array_filter($found, fn (array $m): bool => isset($m['team'])), 'label', 'team');
        $agents = $labels !== [] ? AssignConversation::agents($c->workspace_id) : [];
        foreach ($labels === [] ? [] : InboxTeam::query()->where('workspace_id', $c->workspace_id)->whereIn('id', array_keys($labels))->get() as $team) {
            $members = array_values(array_diff(array_intersect($team->members(), $agents), [$userId]));
            if ($members !== []) {
                $told[] = $labels[$team->id];
                $people += array_fill_keys($members, $team->id); // a quien ya nombraron directamente le llega por eso
            }
        }

        return [$people, $told];
    }

    /** @param array<string, string|null> $people */
    private function tell(Conversation $c, ConversationNote $note, string $userId, array $people): void
    {
        $workspace = Workspace::query()->findOrFail($c->workspace_id);
        $author = Str::before(Str::squish((string) User::query()->whereKey($userId)->value('name')), ' ') ?: (string) __('Alguien de tu equipo');
        $chat = ChatPreview::name($c);
        $teams = InboxTeam::query()->where('workspace_id', $c->workspace_id)->whereIn('id', array_values(array_unique(array_filter($people))))->pluck('name', 'id')->all();
        $groups = [];
        foreach ($people as $person => $team) {
            $groups[$team ?? ''][] = (string) $person;
        }
        foreach ($groups as $team => $userIds) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: self::NOTICE, group: 'conversations',
                title: $team === '' ? __(':who te nombró en el chat de :name', ['who' => $author, 'name' => $chat])
                    : __(':who nombró a :team en el chat de :name', ['who' => $author, 'team' => (string) ($teams[$team] ?? ''), 'name' => $chat]),
                body: '«'.Str::limit(Str::squish($note->body), self::EXCERPT).'»', path: 'bandeja/'.$c->publicId().'?mencion='.$note->publicId(),
                dedupe: 'mention:'.$note->id, subjectType: 'conversation', subjectId: $c->id, userIds: $userIds, excludeUserId: $userId,
                contactId: $c->contact_id, privateBody: true,
            ));
        }
    }
}
