<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Lo que se conversa sobre una nota (0.88.0, docs/diseno/equipo-en-orden.md §7). Quien administra la bandeja le deja un comentario a la
 * persona, y ella contesta en una línea; «Esta nota no cuenta» la saca de los promedios, y la persona puede pedir que se la revisen.
 *
 * Cada cambio toma la fila con candado y vuelve a mirar si se puede: dos personas a la vez no se pisan. Quién puede hacer qué lo dice
 * `ScoreCards` (`can`) y lo revisa aquí. Un comentario le llega **siempre** a la persona (`TeamNotice::$always`).
 */
final class ScoreFeedback
{
    public function __construct(private readonly InboxQuery $inbox, private readonly RecordAuditLog $audit) {}

    /** Deja un comentario, o corrige el que esa misma persona dejó mientras no se lo hayan contestado. */
    public function comment(Workspace $workspace, ConversationScore $score, string $userId, string $text): void
    {
        $new = $this->change($workspace, $score, function (ConversationScore $s) use ($workspace, $userId, $text): bool {
            abort_if($s->user_id === null || $s->user_id === $userId || self::roleOf($workspace, $s->user_id) === null, 409, __('Solo le puedes dejar un comentario a otra persona que siga en tu equipo.'));
            abort_if($s->comment !== null && $s->commented_by !== $userId, 409, __('Alguien ya le dejó un comentario en este chat.'));
            abort_if($s->reply !== null, 409, __('Ya te contestó: el comentario queda como estaba.'));
            $new = $s->comment === null;
            $s->forceFill(['comment' => $text, 'commented_by' => $userId] + ($new ? ['commented_at' => now()] : []))->save();

            return $new;
        });
        // Al corregirlo no se le avisa otra vez: el aviso lleva al comentario, que ya dice lo nuevo.
        if ($new) {
            $this->tell($workspace, $score, 'conversation.quality_comment', __(':name te dejó un comentario', ['name' => self::name($userId)]),
                __('Sobre tu chat con :contact.', ['contact' => $this->contact($score)]), [(string) $score->user_id], 'comment:'.$score->commented_at?->getTimestamp(), always: true);
        }
    }

    /** Quita el comentario y lo que contestó la persona. */
    public function uncomment(Workspace $workspace, ConversationScore $score): void
    {
        $this->change($workspace, $score, function (ConversationScore $s): void {
            $s->forceFill(['comment' => null, 'commented_by' => null, 'commented_at' => null, 'reply' => null, 'replied_at' => null])->save();
        });
    }

    public function reply(Workspace $workspace, ConversationScore $score, string $userId, string $text): void
    {
        $this->change($workspace, $score, function (ConversationScore $s) use ($userId, $text): void {
            abort_if($s->user_id !== $userId || $s->comment === null, 409, __('Ese comentario ya no está.'));
            abort_if($s->reply !== null, 409, __('Ya lo contestaste.'));
            $s->forceFill(['reply' => $text, 'replied_at' => now()])->save();
        });
        if ($score->commented_by !== null) {
            $this->tell($workspace, $score, 'conversation.quality_reply', __(':name contestó tu comentario', ['name' => self::name($userId)]),
                __('Sobre el chat con :contact.', ['contact' => $this->contact($score)]), [$score->commented_by], 'reply:'.$score->commented_at?->getTimestamp());
        }
    }

    /** «Esta nota no cuenta», o vuelve a contarla. Si la persona pidió que la revisaran, se entera de en qué quedó. */
    public function count(Workspace $workspace, ConversationScore $score, string $userId, bool $counts): void
    {
        $changed = $this->change($workspace, $score, function (ConversationScore $s) use ($userId, $counts): bool {
            if ($counts === ($s->excluded_at === null)) {
                return false;
            }
            $s->forceFill(['excluded_by' => $counts ? null : $userId, 'excluded_at' => $counts ? null : now()]
                + ($s->recheck !== null ? ['recheck' => $counts ? 'kept' : 'removed', 'rechecked_by' => $userId, 'rechecked_at' => now()] : []))->save();

            return true;
        });
        if (! $changed) {
            return;
        }
        $this->audit->handle($counts ? 'inbox.quality_counted' : 'inbox.quality_excluded', $this->chat($score), [], $workspace->id, null, $userId);
        SegmentSignals::chatChanged($workspace->id, $score->contact_id); // «Calificación del chat» en los grupos
        if ($score->recheck !== null) {
            $this->answered($workspace, $score);
        }
    }

    /** La persona pide que le revisen la nota, una vez, y puede decir por qué. */
    public function recheck(Workspace $workspace, ConversationScore $score, string $userId, ?string $note): void
    {
        $this->change($workspace, $score, function (ConversationScore $s) use ($userId, $note): void {
            abort_if($s->user_id !== $userId, 403);
            abort_if($s->recheck !== null, 409, __('Ya pediste que revisaran esta nota.'));
            abort_if($s->excluded_at !== null, 409, __('Esta nota ya no cuenta en tu promedio.'));
            $s->forceFill(['recheck' => 'asked', 'recheck_note' => $note, 'recheck_at' => now()])->save();
        });
        $this->tell($workspace, $score, 'conversation.quality_recheck', __(':name pide que revisen una nota', ['name' => self::name($userId)]),
            __('Es del chat con :contact. Decides si la nota se queda o deja de contar.', ['contact' => $this->contact($score)]),
            array_values(array_diff(AssignConversation::managers($workspace->id), [$userId])), 'recheck');
    }

    /** Se revisó y la nota se queda como estaba. */
    public function keep(Workspace $workspace, ConversationScore $score, string $userId): void
    {
        $this->change($workspace, $score, function (ConversationScore $s) use ($userId): void {
            abort_if($s->recheck !== 'asked', 409, __('Otra persona ya revisó esta nota.'));
            $s->forceFill(['recheck' => 'kept', 'rechecked_by' => $userId, 'rechecked_at' => now()])->save();
        });
        $this->answered($workspace, $score);
    }

    /**
     * @template T
     *
     * @param  Closure(ConversationScore): T  $do
     * @return T
     */
    private function change(Workspace $workspace, ConversationScore $score, Closure $do): mixed
    {
        $done = DB::transaction(fn () => $do(ConversationScore::query()->whereKey($score->id)->lockForUpdate()->firstOrFail()));
        $score->refresh();
        $chat = $this->chat($score);
        if ($chat !== null) {
            event(new InboxUpdated($workspace->id, $chat->publicId(), 'edited', $chat->assignee_id));
        }

        return $done;
    }

    /** Le dice a la persona en qué quedó lo que pidió. */
    private function answered(Workspace $workspace, ConversationScore $score): void
    {
        $contact = ['contact' => $this->contact($score)];
        $this->tell($workspace, $score, 'conversation.quality_rechecked', __('Revisaron la nota que pediste'),
            $score->excluded_at !== null ? __('Ya no cuenta en tu promedio. Es la del chat con :contact.', $contact) : __('Se queda como estaba. Es la del chat con :contact.', $contact),
            [(string) $score->user_id], 'rechecked:'.$score->recheck);
    }

    /**
     * El aviso abre el chat en esa nota; a quien ya no puede abrirlo (se lo pasaron a otra persona) lo lleva a «Calidad».
     *
     * @param  list<string>  $to  IDs internos
     */
    private function tell(Workspace $workspace, ConversationScore $score, string $kind, string $title, string $body, array $to, string $dedupe, bool $always = false): void
    {
        foreach ($to as $userId) {
            $open = $this->inbox->visible(Conversation::query()->whereKey($score->conversation_id), $userId, self::roleOf($workspace, $userId)?->can('viewAllContacts') === true)->first(['id']);
            $path = $kind === 'conversation.quality_recheck' || $open === null ? 'bandeja?tab=metricas&ver=calidad' : 'bandeja/'.$open->publicId().'?nota='.$score->publicId();
            DeliverTeamNotice::for($workspace, new TeamNotice(kind: $kind, group: 'conversations', title: $title, body: $body, path: $path, dedupe: 'quality:'.$score->id.':'.$dedupe,
                subjectType: 'conversation', subjectId: $score->conversation_id, userIds: [$userId], always: $always));
        }
    }

    private static function roleOf(Workspace $workspace, string $userId): ?WorkspaceRole
    {
        $role = DB::table('workspace_user')->where('workspace_id', $workspace->id)->where('user_id', $userId)->value('role');

        return is_string($role) ? WorkspaceRole::tryFrom($role) : null;
    }

    private static function name(string $userId): string
    {
        return (string) User::query()->whereKey($userId)->value('name');
    }

    private function chat(ConversationScore $score): ?Conversation
    {
        return Conversation::query()->find($score->conversation_id);
    }

    private function contact(ConversationScore $score): string
    {
        $chat = $this->chat($score);

        return $chat !== null ? ChatPreview::name($chat) : (string) __('un cliente');
    }
}
