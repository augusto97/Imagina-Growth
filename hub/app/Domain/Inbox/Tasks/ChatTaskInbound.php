<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Capture\Support\WidgetClaimCode;
use App\Domain\Cases\Listeners\CaseClaimInbound;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Intelligence\Ai\Agent\Listeners\ActionConfirmationReply;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Llegó un mensaje a un chat con una acción en curso (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6): encola el paso
 * siguiente con unos segundos de espera, para que varios mensajes seguidos cuenten como una respuesta. Un mensaje del
 * cliente nunca recibe dos: lo que ya atiende otro (un horario, el «Confirmo» de un recordatorio, un pedido…) no mueve la
 * acción. Corre dentro del webhook: en casi todos los chats termina con una consulta por clave.
 */
final class ChatTaskInbound
{
    /** Lo que `AppointmentReply` entiende escrito, si hay una cita próxima. */
    private const APPOINTMENT_WORDS = '/^(?:(?:si )?confirm(?:o|ar|ado|ada)|reprogramar|reagendar|cambiar(?: la)? hora|cambiar cita)$/';

    public function __construct(private readonly CurrentWorkspace $current) {}

    public function handle(InboundMessageReceived $event): void
    {
        if ($event->conversationId === null || $event->optedOutByKeyword) {
            return; // la baja la termina `OnInboundMessage`
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $conversation = Conversation::query()->find($event->conversationId);
            $task = $conversation?->ai_hold === 'task' ? ChatTasks::live($conversation->id) : null;
            $message = $task !== null ? Message::query()->find($event->messageId) : null;
            if ($conversation === null || $task === null || $message === null) {
                return;
            }
            if (ChatBookingIds::is(self::button($message))) {
                // Tocó un servicio, un horario o «Ver otros días»: lo atiende `ChatBookingReply`. Lo que alcanzó a escribir antes
                // del toque ya no espera respuesta.
                ChatTask::query()->whereKey($task->id)->where('status', 'running')->update(['last_inbound_id' => $message->id, 'expires_at' => ChatTasks::expiresAt($task)]);

                return;
            }
            if (self::mine($conversation, $message)) {
                AdvanceChatTask::dispatch($workspace->id, $conversation->id, $message->id)->delay(max(0, (int) config('igr-inbox.tasks.debounce_seconds', 3)));
            }
        });
    }

    /** ¿Es una respuesta a la acción, o ese mensaje lo contesta otro? */
    public static function mine(Conversation $conversation, Message $message): bool
    {
        $payload = (array) $message->payload;
        $button = self::button($message);
        if ($button !== null) {
            return ChatBookingIds::isTask($button); // los demás botones (un horario, un recordatorio, un pedido) tienen quién los atienda
        }
        $text = is_string($payload['text'] ?? null) ? $payload['text'] : '';
        if (WidgetClaimCode::claim($text) !== null || ActionConfirmationReply::handles($conversation, $message) || CaseClaimInbound::handles($conversation, $message)) {
            return false;
        }

        return preg_match(self::APPOINTMENT_WORDS, LeadBrief::normalize($text)) !== 1
            || ! Appointment::query()->where('contact_id', $conversation->contact_id)->whereIn('status', Appointment::ACTIVE)
                ->where('starts_at', '>', now())->where('starts_at', '<=', now()->addHours(BookingSettings::MAX_REMINDER_HOURS))->exists();
    }

    private static function button(Message $message): ?string
    {
        $button = ((array) $message->payload)['button_payload'] ?? null;

        return is_string($button) && $button !== '' ? $button : null;
    }
}
