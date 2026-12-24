<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Support\TeamMembership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Posponer» un chat (0.88.0, docs/diseno/equipo-en-orden.md §2.2): queda en espera y vuelve solo a esa hora, a nombre de quien lo tiene, o
 * antes si el cliente escribe. Son las dos cosas que ya había, juntas: el estado «En espera» (`UpdateConversation::status`) y «Recuérdame»
 * (`ChatReminders`). Sin dueño, el aviso le llega a quien lo pospuso; si fue una automatización (0.93.0), a quienes reciben los chats sin
 * dueño. Posponerlo otra vez cambia la hora.
 */
final class SnoozeChat
{
    public function __construct(private readonly UpdateConversation $update, private readonly ChatReminders $reminders) {}

    public function handle(Conversation $conversation, CarbonImmutable $until, string $actor): InboxReminder
    {
        return DB::transaction(function () use ($conversation, $until, $actor): InboxReminder {
            $owner = $conversation->assignee_id;
            $by = ChatActor::flowId($actor) !== null ? 'system' : $actor;
            $reminder = $this->reminders->snooze($conversation, $owner !== null && TeamMembership::has($conversation->workspace_id, $owner) ? $owner : $by, $until);
            $extra = ['until' => $until->utc()->toIso8601String()];
            if ($conversation->status !== 'pending') {
                $this->update->status($conversation, 'pending', $actor, $extra);

                return $reminder;
            }
            // Ya estaba en espera: la historia dice hasta cuándo.
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'status', $actor, ['from' => 'pending', 'to' => 'pending'] + $extra);
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'status', $conversation->assignee_id));

            return $reminder;
        });
    }
}
