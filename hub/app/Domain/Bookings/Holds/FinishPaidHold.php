<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Actions\AppointmentCalendar;
use App\Domain\Bookings\Actions\AppointmentNotifier;
use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\AppointmentEvents;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Todo lo que sigue a una cita que nació de un pago (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.2): el evento, el
 * calendario con su Meet o Teams, el mensaje con el pago y la cita, el traspaso al equipo y cerrar el enlace. Cada paso
 * tiene su clave y `finished_at` va al final: si el proceso muere a la mitad, `igr:bookings:holds` lo repite y nada sale dos
 * veces.
 */
final class FinishPaidHold
{
    public function __construct(
        private readonly AppointmentCalendar $calendar,
        private readonly AppointmentNotifier $notifier,
        private readonly BookingChatMessages $chat,
        private readonly UpdateConversation $update,
    ) {}

    /** @param bool $confirmedInChat quien llama ya le responde en el chat (`ChatBookingReply`): solo sale el correo */
    public function handle(Workspace $ws, BookingHold $hold, Appointment $appointment, bool $confirmedInChat = false): void
    {
        if ($hold->finished_at !== null) {
            return;
        }
        $service = BookingService::query()->find($appointment->service_id);
        // La cancelaron mientras tanto (o devolvieron el pago): ya no se le confirma.
        if ($service !== null && $appointment->isActive()) {
            $told = RedisKey::for($ws->id, 'hold:event:'.$hold->id);
            if (! Cache::has($told)) {
                AppointmentEvents::booked($ws, $appointment, $service);
                Cache::put($told, 1, now()->addDays(7));
            }
            $this->calendar->afterChange($ws->id, $appointment, $service);
            $sent = $confirmedInChat || $this->chat->confirmed($ws, $hold, $appointment);
            $this->notifier->send($ws, $appointment, 'confirmation', whatsapp: ! $sent);
            if (! $confirmedInChat) {
                $this->handOver($ws, $hold, $appointment, $service);
            }
        }
        // El enlace ya cumplió: que nadie lo pague otra vez.
        CancelLinkAtGateway::for($ws->id, $hold->payment_link_id);
        $hold->forceFill(['finished_at' => now()])->save();
    }

    /** «Cuando agenda una cita, pásala a tu equipo» (0.8.0), igual que una cita sin pago del chat. */
    private function handOver(Workspace $ws, BookingHold $hold, Appointment $appointment, BookingService $service): void
    {
        $conversation = $hold->conversation_id !== null ? Conversation::query()->find($hold->conversation_id) : null;
        if ($conversation === null || $conversation->ai_mode === 'off' || empty(AgentSettings::current($ws->id)->handoffRules()['on_booking'])) {
            return;
        }
        $this->update->handoff($conversation, 'booked', 'ai', __('Pagó y agendó :service para el :when.', [
            'service' => $service->name, 'when' => ChatSlots::when($ws, CarbonImmutable::instance($appointment->starts_at)),
        ]));
    }
}
