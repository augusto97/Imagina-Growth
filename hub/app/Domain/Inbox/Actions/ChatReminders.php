<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\LaterRefused;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Recuérdame» en un chat (0.32.0, revisión de módulos C7, modulos.md M11). Es de quien lo pide: solo esa persona lo ve,
 * lo cancela y recibe el aviso.
 *
 * - `create`: a lo sumo `MAX_PER_PERSON` pendientes por persona y chat; la nota (opcional) va cifrada.
 * - `fire` (lo llama `igr:inbox:later` cada minuto): una sola vez (`pending` → `done` con un `UPDATE` condicionado),
 *   el chat sube en la bandeja (`last_message_at`, la columna por la que se ordena la lista) y, si estaba cerrado o en
 *   espera, vuelve a «Abiertas» (0.81.0); queda la línea `reminder`
 *   en la historia y el aviso `conversation.reminder` llega por el centro de avisos.
 * - `cancelOnReply` (desde `OnInboundMessage`): si el cliente escribe primero, se cancelan los que lo pedían.
 *
 * «Posponer» (0.88.0, `SnoozeChat`) es uno de estos con `snooze`: uno por chat, aparte de los `MAX_PER_PERSON`; al llegar la hora el aviso
 * es de quien tenga el chat, los que vuelven a la vez avisan una sola vez (`together`) y, si el chat ya no está en espera, no hace nada.
 */
final class ChatReminders
{
    public const MAX_PER_PERSON = 3;

    public const NOTE_MAX = 200;

    /** @var array<string, list<Conversation>>|null los pospuestos que volvieron, por persona (`together`) */
    private ?array $back = null;

    public function __construct(private readonly UpdateConversation $update) {}

    public function create(Conversation $conversation, string $userId, CarbonImmutable $at, bool $cancelOnReply, ?string $note): InboxReminder
    {
        $pending = InboxReminder::query()->where('conversation_id', $conversation->id)->where('user_id', $userId)->where('status', 'pending')->where('snooze', false)->count();
        if ($pending >= self::MAX_PER_PERSON) {
            throw new LaterRefused('limit', __('Ya tienes :count recordatorios en este chat: cancela uno antes de pedir otro.', ['count' => self::MAX_PER_PERSON]));
        }
        $note = $note !== null ? trim($note) : null;

        return InboxReminder::query()->create([
            'workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'user_id' => $userId,
            'remind_at' => $at, 'cancel_on_reply' => $cancelOnReply,
            'note' => $note !== null && $note !== '' ? mb_substr($note, 0, self::NOTE_MAX) : null,
            'status' => 'pending',
        ]);
    }

    /** El que tiene el chat en espera hasta una hora. El de antes, si había, queda cambiado por este. */
    public function snooze(Conversation $conversation, string $userId, CarbonImmutable $at): InboxReminder
    {
        self::endSnooze($conversation, 'replaced');

        return InboxReminder::query()->create([
            'workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'user_id' => $userId,
            'remind_at' => $at, 'cancel_on_reply' => true, 'snooze' => true, 'status' => 'pending',
        ]);
    }

    /**
     * La hora a la que volvía ya no cuenta. Abrirlo o cerrarlo no la quita (así «Deshacer» lo deja pospuesto otra vez, y `fire` no lo toca);
     * ponerlo en espera a mano, sí: eso es sin hora.
     */
    public static function endSnooze(Conversation $conversation, string $why = 'manual'): void
    {
        InboxReminder::query()->where('conversation_id', $conversation->id)->where('status', 'pending')->where('snooze', true)
            ->update(['status' => 'cancelled', 'cancel_reason' => $why, 'cancelled_at' => now(), 'updated_at' => now()]);
    }

    /** ¿Alguien lo pospuso y todavía no vuelve? El chat está en espera a propósito. */
    public static function snoozed(Conversation $conversation): bool
    {
        return $conversation->status === 'pending'
            && InboxReminder::query()->where('conversation_id', $conversation->id)->where('status', 'pending')->where('snooze', true)->exists();
    }

    /**
     * Cuándo vuelve cada chat pospuesto (para la lista y el chat). Quien llama pasa los que están en espera.
     *
     * @param  array<int, mixed>  $conversations
     * @return array<string, string>
     */
    public static function backAt(array $conversations): array
    {
        return $conversations === [] ? [] : InboxReminder::query()->whereIn('conversation_id', $conversations)->where('status', 'pending')->where('snooze', true)
            ->get(['conversation_id', 'remind_at'])->mapWithKeys(fn (InboxReminder $r): array => [$r->conversation_id => $r->remind_at->toIso8601String()])->all();
    }

    public function cancel(InboxReminder $reminder): void
    {
        $done = InboxReminder::query()->whereKey($reminder->id)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'cancel_reason' => 'manual', 'cancelled_at' => now(), 'updated_at' => now()]);
        if ($done === 0) {
            throw new LaterRefused('gone', __('Ese recordatorio ya no está pendiente.'), 409);
        }
    }

    /** @return int cuántos se cancelaron */
    public static function cancelOnReply(Conversation $conversation): int
    {
        return InboxReminder::query()->where('conversation_id', $conversation->id)->where('status', 'pending')->where('cancel_on_reply', true)
            ->update(['status' => 'cancelled', 'cancel_reason' => 'replied', 'cancelled_at' => now(), 'updated_at' => now()]);
    }

    /** @return bool si este proceso lo disparó (otro proceso o un reintento no lo repiten) */
    public function fire(Workspace $workspace, string $reminderId): bool
    {
        $now = now();
        $claimed = DB::table('inbox_reminders')->where('workspace_id', $workspace->id)->where('id', $reminderId)->where('status', 'pending')
            ->where('remind_at', '<=', $now)->update(['status' => 'done', 'fired_at' => $now, 'updated_at' => $now]);
        if ($claimed !== 1) {
            return false;
        }
        $reminder = InboxReminder::query()->find($reminderId);
        $conversation = $reminder !== null ? Conversation::query()->find($reminder->conversation_id) : null;
        if ($reminder === null || $conversation === null) {
            return false;
        }
        // Pospuesto (0.88.0): alguien ya lo reabrió o lo cerró; volver a subirlo sería deshacerle su cambio.
        if ($reminder->snooze && $conversation->status !== 'pending') {
            return false;
        }
        // Sube en la bandeja: la lista se ordena por `last_message_at` (la misma columna que mueve un mensaje nuevo).
        $conversation->forceFill(['last_message_at' => $now])->save();
        // La lista muestra los abiertos: uno cerrado o en espera vuelve a «Abiertas» para que se encuentre (0.81.0).
        if ($conversation->status !== 'open' && ! $conversation->isBlocked()) {
            $this->update->status($conversation, 'open', 'system', ['reason' => 'reminder']);
        }
        ConversationEvent::record($workspace->id, $conversation->id, 'reminder', $reminder->user_id, ['at' => $reminder->remind_at->toIso8601String()]);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'reminder', $conversation->assignee_id));
        if (! $reminder->snooze) {
            $this->tell($workspace, $conversation, [$reminder->user_id], 'reminder:'.$reminder->id, $reminder->note);

            return true;
        }
        // Mientras estuvo pospuesto no contaba como atrasado (`WatchResponseTime`). Si el cliente sigue esperando, desde ahora sí.
        WatchResponseTime::begin($conversation, $now);
        $people = self::whoHasIt($workspace, $conversation, $reminder->user_id);
        if ($this->back !== null) {
            foreach ($people as $user) {
                $this->back[$user][] = $conversation;
            }

            return true;
        }
        $this->tell($workspace, $conversation, $people, 'reminder:'.$reminder->id, __('Estaba pospuesto hasta ahora.'));

        return true;
    }

    /**
     * El pospuesto es de quien tenga el chat ahora o, sin dueño, de quien lo pospuso. Si ya no están en el equipo, de quienes reciben los
     * chats sin dueño: que alguien se entere de que volvió.
     *
     * @return list<string>
     */
    private static function whoHasIt(Workspace $workspace, Conversation $conversation, string $snoozedBy): array
    {
        foreach ([$conversation->assignee_id, $snoozedBy] as $user) {
            if (TeamMembership::has($workspace->id, $user)) {
                return [(string) $user];
            }
        }

        return InboxAlerts::targets($workspace, null, $conversation->team_id);
    }

    /**
     * Los pospuestos que vuelven a la misma hora (20 «mañana a las 9») le llegan a cada quien en un solo aviso.
     *
     * @param  callable(): void  $fire  llama a `fire` con cada uno
     */
    public function together(Workspace $workspace, callable $fire): void
    {
        $this->back = [];
        try {
            $fire();
        } finally {
            $back = $this->cameBack();
        }
        foreach ($back as $user => $chats) {
            if (count($chats) === 1) {
                $this->tell($workspace, $chats[0], [(string) $user], 'snooze:'.$chats[0]->id.':'.now()->format('YmdHi'), __('Estaba pospuesto hasta ahora.'));

                continue;
            }
            $mine = array_filter($chats, fn (Conversation $c): bool => $c->assignee_id !== (string) $user) === [];
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.reminder', group: 'conversations', title: __('Volvieron :count chats que estaban pospuestos', ['count' => count($chats)]),
                body: __('Están arriba en la bandeja.'), path: $mine ? 'bandeja?vista=mios' : 'bandeja',
                dedupe: 'snooze:'.$user.':'.now()->format('YmdHi'), userIds: [(string) $user],
            ));
        }
    }

    /** @return array<string, list<Conversation>> */
    private function cameBack(): array
    {
        $back = $this->back ?? [];
        $this->back = null;

        return $back;
    }

    /** @param  list<string>  $userIds */
    private function tell(Workspace $workspace, Conversation $conversation, array $userIds, string $dedupe, ?string $body): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.reminder', group: 'conversations', title: __('Vuelve al chat de :name', ['name' => ChatPreview::name($conversation)]),
            body: $body ?? __('Ya es la hora que elegiste: el chat está arriba en la bandeja.'),
            path: 'bandeja/'.$conversation->publicId(),
            dedupe: $dedupe, subjectType: 'conversation', subjectId: $conversation->id,
            userIds: $userIds, contactId: $conversation->contact_id, quoteChat: $conversation->id,
        ));
    }
}
