<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\LaterRefused;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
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
 */
final class ChatReminders
{
    public const MAX_PER_PERSON = 3;

    public const NOTE_MAX = 200;

    public function __construct(private readonly UpdateConversation $update) {}

    public function create(Conversation $conversation, string $userId, CarbonImmutable $at, bool $cancelOnReply, ?string $note): InboxReminder
    {
        $pending = InboxReminder::query()->where('conversation_id', $conversation->id)->where('user_id', $userId)->where('status', 'pending')->count();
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
        // Sube en la bandeja: la lista se ordena por `last_message_at` (la misma columna que mueve un mensaje nuevo).
        $conversation->forceFill(['last_message_at' => $now])->save();
        // La lista muestra los abiertos: uno cerrado o en espera vuelve a «Abiertas» para que se encuentre (0.81.0).
        if ($conversation->status !== 'open' && ! $conversation->isBlocked()) {
            $this->update->status($conversation, 'open', 'system', ['reason' => 'reminder']);
        }
        ConversationEvent::record($workspace->id, $conversation->id, 'reminder', $reminder->user_id, ['at' => $reminder->remind_at->toIso8601String()]);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'reminder', $conversation->assignee_id));
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.reminder', group: 'conversations', title: __('Vuelve al chat de :name', ['name' => ChatPreview::name($conversation)]),
            body: $reminder->note ?? __('Ya es la hora que elegiste: el chat está arriba en la bandeja.'),
            path: 'bandeja/'.$conversation->publicId(),
            dedupe: 'reminder:'.$reminder->id, subjectType: 'conversation', subjectId: $conversation->id,
            userIds: [$reminder->user_id], contactId: $conversation->contact_id, quoteChat: $conversation->id,
        ));

        return true;
    }
}
