<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Listeners;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Flows\Support\PurchaseSinceTrigger;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/**
 * Respuestas al recordatorio de la cita por WhatsApp (M18): «Confirmo» (texto o
 * botón de respuesta rápida con el payload `appt_confirm`) confirma la cita del
 * mensaje al que respondió (0.84.0) o, si no se sabe, la próxima del contacto en las
 * siguientes 48 horas; «Reprogramar» (`appt_reschedule`)
 * le responde con el enlace para elegir otro horario. La respuesta va como mensaje
 * de servicio: la persona acaba de escribir, la ventana de 24 h está abierta.
 */
final class AppointmentReply
{
    private const CONFIRM = ['confirmo', 'confirmar', 'si confirmo', 'confirmado', 'confirmada', 'si, confirmo', 'sí confirmo', 'sí, confirmo'];

    private const RESCHEDULE = ['reprogramar', 'reagendar', 'cambiar hora', 'cambiar la hora', 'cambiar cita'];

    /** Los botones de respuesta rápida de los recordatorios (y la respuesta numerada que los reemplaza sin botones). */
    public const BUTTONS = ['appt_confirm', 'appt_reschedule'];

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly ChangeAppointment $change,
        private readonly MessageDispatcher $dispatcher,
    ) {}

    public function handle(InboundMessageReceived $event): void
    {
        // Solo un botón o una respuesta corta («Confirmo», «Reprogramar») le sirven: lo demás sale sin consultar (0.42.0).
        if ($event->optedOutByKeyword || ! $event->mayBe(short: true)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $message = Message::query()->find($event->messageId);
            if ($message === null) {
                return;
            }
            // Cualquiera puede poner el correo de otra persona como remitente (0.96.0): sin comprobarlo, no se toca su cita.
            if ($message->channel === Channel::Email && ! InboundEmail::provenFor($message)) {
                return;
            }
            $payload = (array) $message->payload;
            $button = (string) ($payload['button_payload'] ?? '');
            $text = trim(Str::lower(Str::ascii((string) ($payload['text'] ?? ''))), " \t\n\r\0\x0B.!¡✅👍");
            $intent = match (true) {
                $button === 'appt_confirm', in_array($text, array_map(fn ($w) => Str::ascii($w), self::CONFIRM), true) => 'confirm',
                $button === 'appt_reschedule', in_array($text, self::RESCHEDULE, true) => 'reschedule',
                default => null,
            };
            if ($intent === null) {
                return;
            }
            $appointment = self::repliedTo($message);
            // «Confirmo» escrito a otro asistente (0.87.0): solo vale si tocó un botón nuestro o respondió al recordatorio.
            if ($appointment === null && $button === '' && OtherAssistant::waiting($message)) {
                return;
            }
            $appointment ??= Appointment::query()->where('contact_id', $event->contactId)->whereIn('status', Appointment::ACTIVE)
                ->where('starts_at', '>', now())->where('starts_at', '<=', now()->addHours(BookingSettings::MAX_REMINDER_HOURS))->orderBy('starts_at')->first();
            if ($appointment === null) {
                return;
            }
            if ($intent === 'confirm') {
                $this->change->mark($workspace, $appointment, 'confirmed', 'contact');
                $reply = __('¡Gracias! Tu cita quedó confirmada. Te esperamos.');
            } else {
                $reply = __('Claro. Elige el nuevo horario aquí: :url', ['url' => BookingSettings::manageUrl($workspace, (string) $appointment->manage_token).'?reprogramar=1']);
            }
            $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id, contactId: $event->contactId, channel: $message->channel === Channel::Email ? Channel::Email : Channel::WhatsApp, kind: MessageKind::Service,
                sourceType: 'system', sourceId: $appointment->publicId(), context: ['text' => $reply],
                idempotencyKey: 'appt:'.$appointment->id.':reply:'.$event->messageId,
                // A un correo se le contesta en su hilo (0.96.0).
                channelAccountId: $message->channel === Channel::Email ? $message->channel_account_id : null,
                conversationId: $message->channel === Channel::Email ? $message->conversation_id : null,
            ));
        });
    }

    /** La cita del mensaje que citó (un recordatorio de la agenda o de una automatización), si sigue en pie. */
    private static function repliedTo(Message $inbound): ?Appointment
    {
        $context = ((array) $inbound->payload)['context_id'] ?? null;
        $sent = is_string($context) ? ProviderMessages::find((string) $inbound->channel_account_id, $context, $inbound->contact_id, ['direction', 'source_type', 'source_id', 'idempotency_key']) : null;
        if ($sent?->direction !== 'out') {
            return null;
        }
        $props = (array) (((array) PurchaseSinceTrigger::run($sent)?->context)['props'] ?? []);
        $id = $sent->source_type === 'system' ? $sent->source_id : ($props['appointment_id'] ?? null);
        $appointment = is_string($id) ? Appointment::findByPublicId($id) : null;

        return $appointment !== null && $appointment->contact_id === $inbound->contact_id && $appointment->isActive() && $appointment->starts_at->isFuture() ? $appointment : null;
    }
}
