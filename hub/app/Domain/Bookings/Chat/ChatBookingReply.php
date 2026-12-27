<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Actions\ScheduleAppointment;
use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PackageExpires;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Holds\PlacePaidHold;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Inbox\Tasks\BookingTask;
use App\Domain\Inbox\Tasks\ChatTasks;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\TeamApproval;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Services\Leads\Listeners\ChatLeadListener;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * El cliente tocó una opción de la agenda en WhatsApp (M18, auditoría §5.1 función 4):
 * agenda, mueve o cancela la cita con las reglas de la agenda (ScheduleAppointment y
 * ChangeAppointment: sin cruces, con el candado y la revisión dentro de la transacción,
 * en la zona del negocio) y le confirma en el chat. La cita queda en su lead (LeadIntake,
 * origen `booking`) y en Google Calendar si está conectado (en cola).
 *
 * Si el horario se ocupó mientras elegía, le ofrece los que siguen libres ese día. Tocar
 * dos veces la misma opción no agenda dos veces. La respuesta es de servicio: la persona
 * acaba de escribir, la ventana de 24 h está abierta. Esta respuesta no pasa por el modelo
 * (el agente no atiende estos toques). Corre en la cola `default`, fuera del webhook de Meta:
 * agendar crea el lead y lo puntúa, y el webhook debe responder rápido. Un reintento no
 * duplica nada (la cita ya agendada se reconoce y la respuesta lleva la clave del entrante).
 *
 * Desde la 0.79.0 quién puede agendar y si paga antes lo decide `BookingRules` en cada toque (un botón viejo no se salta
 * nada). Lo que se paga queda apartado y sale el enlace (`HoldChatMessages`); con un pago que se quedó sin hora, la hora
 * que toque lo usa y no se cobra otra vez. A quien no puede se le responde sin decirle la regla y sigue una persona. Si el
 * toque responde a una acción que inició un asesor (`ChatTask`), el equipo responde por quién es y la acción termina.
 *
 * Si mover o cancelar lo autoriza el equipo (0.90.0), el toque lo pide y no lo hace (`permission`). El enlace de su cita, en la página,
 * sigue siendo del cliente: ahí la cambia él mismo.
 *
 * @phpstan-type Reply array{text?: string, interactive?: array<string, mixed>, booked?: string, ended?: 'booked'|'held', booking?: string, handoff?: true, why?: string}
 */
final class ChatBookingReply implements ShouldQueue
{
    public string $queue = 'default';

    /** Intentos del worker; explícitos para no depender del supervisor de Horizon (perfil pequeño). */
    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly ScheduleAppointment $schedule,
        private readonly ChangeAppointment $change,
        private readonly PlacePaidHold $place,
        private readonly ChatSlots $slots,
        private readonly BookingRules $rules,
        private readonly BookingChatMessages $holds,
        private readonly MessageDispatcher $dispatcher,
        private readonly UpdateConversation $update,
        private readonly EndChatTask $endTask,
        private readonly BookingTask $booking,
        private readonly ActionRunners $runners,
    ) {}

    /** Solo el toque de un horario (o su respuesta numerada) le sirve (0.42.0): con un texto no se encola. */
    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->mayBe();
    }

    public function handle(InboundMessageReceived $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $message = Message::query()->find($event->messageId);
            $button = $message !== null ? (((array) $message->payload)['button_payload'] ?? null) : null;
            $choice = ChatBookingIds::parse(is_string($button) ? $button : null);
            if ($message === null || $choice === null) {
                return;
            }
            $conversation = $event->conversationId !== null ? Conversation::query()->find($event->conversationId) : null;
            $task = ChatTasks::booking($conversation?->id);
            $identity = self::identity($message, $task, $conversation);
            $start = $choice['start'] ?? CarbonImmutable::now();
            try {
                $reply = match ($choice['action']) {
                    'book' => $this->bookSlot($workspace, $event->contactId, $choice['id'], $start, $message, $conversation, $task),
                    'use_payment' => $this->usePayment($workspace, $event->contactId, $choice['id'], $start, $identity, $conversation),
                    'service', 'more' => $this->offerSlots($workspace, $event->contactId, $choice['id'], $choice['start'], $identity, $conversation, $task),
                    'reschedule' => $this->move($workspace, $event->contactId, $choice['id'], $start, $conversation),
                    'cancel' => $this->cancel($workspace, $event->contactId, $choice['id'], $conversation),
                    'keep' => $this->keep($workspace, $event->contactId, $choice['id'], $conversation),
                };
            } catch (Throwable $e) {
                report($e);
                $reply = ['text' => __('No pude completar eso. Una persona del equipo te ayuda en breve.'), 'handoff' => true];
            }
            $this->reply($workspace, $event->contactId, $message, $conversation, $reply);
            if ($conversation !== null) {
                $this->after($workspace, $conversation, $task, $reply);
            }
        });
    }

    /**
     * Lo que sigue en el chat después de responder.
     *
     * @param  Reply  $reply
     */
    private function after(Workspace $workspace, Conversation $conversation, ?ChatTask $task, array $reply): void
    {
        if (isset($reply['ended'], $reply['booking'])) {
            $this->endTask->scheduled($conversation, $reply['ended'], $reply['booking']);
        }
        if (isset($reply['handoff']) && ($conversation->ai_mode !== 'off' || $conversation->ai_hold === 'task')) {
            // Se le dijo que sigue una persona (0.79.0): el chat queda esperándola. Si ya la atiende alguien, no se toca.
            $this->update->handoff($conversation, 'needs_person', 'ai', $reply['why'] ?? null);

            return;
        }
        // «Cuando agenda una cita, pásala a tu equipo» (0.8.0): la IA deja el chat con un resumen y avisa. En una acción del
        // chat, quién sigue ya lo eligió el asesor al iniciarla.
        if (isset($reply['booked']) && $task === null && $conversation->ai_mode !== 'off' && ! empty(AgentSettings::current($workspace->id)->handoffRules()['on_booking'])) {
            $this->update->handoff($conversation, 'booked', 'ai', $reply['booked']);
        }
    }

    /**
     * De dónde sabemos quién es (0.79.0, `BookingRules`): escribe desde su propio número o cuenta; en el chat de la web pudo
     * escribir el correo de otra persona (`typed`), salvo que lo haya comprobado con un código (0.90.0), y en un correo (0.96.0), poner otro remitente; y en una acción que inició
     * un asesor, responde el equipo.
     *
     * @return 'chat'|'team'|'typed'
     */
    private static function identity(Message $message, ?ChatTask $task, ?Conversation $conversation): string
    {
        return $task !== null ? 'team' : (in_array($message->channel, ChatIdentity::UNSURE, true) && ChatIdentity::of($conversation) !== ChatIdentity::PROVEN ? 'typed' : 'chat');
    }

    /** @return Reply */
    private function bookSlot(Workspace $workspace, string $contactId, string $serviceId, CarbonImmutable $start, Message $message, ?Conversation $conversation, ?ChatTask $task): array
    {
        $service = BookingService::query()->find($serviceId);
        $contact = Contact::withTrashed()->find($contactId);
        if ($service === null || $contact === null) {
            return self::notHere();
        }
        $same = Appointment::query()->where('contact_id', $contactId)->where('service_id', $service->id)->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', $start->utc())->first();
        if ($same !== null) {
            return $this->already($workspace, $service, $same, __('Ya tienes esa cita agendada.'));
        }
        // Ya pagó por este servicio y se quedó sin hora (0.79.0): esa hora usa su pago, aunque toque un botón de antes.
        $identity = self::identity($message, $task, $conversation);
        $paid = ChatSlots::paidHold($contactId, $service->id, $identity, $conversation?->id);
        if ($paid !== null) {
            return $this->usePayment($workspace, $contactId, $paid->id, $start, $identity, $conversation);
        }
        try {
            $outcome = $this->schedule->handle($workspace, $service, $start, $contact, new BookingRequest(
                identity: $identity, channel: $task !== null ? 'inbox' : 'agent',
                source: ['channel' => ChatLeadListener::originFor($message->channel->value) ?? $message->channel->value],
                siteId: BookingSettings::site($workspace)?->id, conversation: $conversation, userId: $task?->started_by, confirmedInChat: true));
        } catch (SlotTaken) {
            return $this->taken($workspace, $service, $start, $this->rules->decide($workspace, $service, $contact, $identity, 'chat'));
        } catch (BookingNotAllowed $e) {
            return $this->notAllowed($workspace, $contactId, $service, $e->decision);
        } catch (BookingBusy) {
            return self::busy(ChatBookingIds::book($service->id, $start));
        } catch (PaymentLinkFailed $e) {
            // Quien sigue el chat ve qué quería y por qué no salió, sin preguntárselo.
            return ['text' => __('No pudimos crear tu enlace de pago. Una persona del equipo te ayuda en breve.'), 'handoff' => true,
                'why' => __('Quiso reservar :service para el :when y no salió el enlace de pago. :why', ['service' => $service->name, 'when' => ChatSlots::when($workspace, $start), 'why' => $e->getMessage()])];
        }
        if ($outcome->hold !== null && $outcome->link !== null) {
            // Se paga antes (0.79.0): queda apartada y le llega el enlace. Tocar otra vez no crea otro ni repite el mensaje.
            return ($this->holds->held($workspace, $outcome->hold, $outcome->link) ? [] : ['text' => HoldChatMessages::heldText($workspace, $outcome->hold, $outcome->link)])
                + ['ended' => 'held', 'booking' => $outcome->hold->id];
        }

        return $this->booked($workspace, $service, $outcome->appointment ?? throw new LogicException('booking_without_appointment'), __('¡Listo! Tu cita quedó agendada.'));
    }

    /**
     * Pone en esa hora un pago que se quedó sin hora (0.79.0): solo el de esta persona y una sola vez.
     *
     * @param  'chat'|'team'|'typed'  $identity
     * @return Reply
     */
    private function usePayment(Workspace $workspace, string $contactId, string $holdId, CarbonImmutable $start, string $identity, ?Conversation $conversation): array
    {
        $hold = ChatSlots::holdsOf($contactId, $identity, $conversation?->id)->find($holdId);
        $service = $hold !== null ? BookingService::query()->find($hold->service_id) : null;
        if ($hold === null || $service === null) {
            return self::notHere();
        }
        $appointment = $hold->status === 'booked' ? $this->own($contactId, $hold->id) : null;
        if ($appointment !== null) {
            return $this->already($workspace, $service, $appointment, __('Ya tienes tu cita.'));
        }
        if ($hold->status !== 'unplaced') {
            return ['text' => __('Ese pago ya no se puede usar por aquí. Una persona del equipo te ayuda en breve.'), 'handoff' => true];
        }
        try {
            $appointment = $this->place->handle($workspace, $hold, $start, confirmedInChat: true);
        } catch (SlotTaken) {
            // Lo que ya pagó no mira las reglas del servicio.
            return $this->taken($workspace, $service, $start, new BookingDecision(allowed: true), $hold);
        } catch (BookingBusy) {
            return self::busy(ChatBookingIds::usePayment($hold->id, $start));
        }

        return $this->booked($workspace, $service, $appointment, __('¡Listo! Tu cita quedó confirmada.'));
    }

    /**
     * Los horarios de un servicio (0.79.0): lo eligió de las opciones o tocó «Ver otros días» (`$after`, la última hora que vio).
     * En una acción del chat, los primeros son para cuando eligió el asesor (`BookingTask::chosen`).
     *
     * @param  'chat'|'team'|'typed'  $identity
     * @return Reply
     */
    private function offerSlots(Workspace $workspace, string $contactId, string $serviceId, ?CarbonImmutable $after, string $identity, ?Conversation $conversation, ?ChatTask $task): array
    {
        $service = BookingService::query()->find($serviceId);
        $contact = Contact::withTrashed()->find($contactId);
        if ($service === null || $contact === null) {
            return self::notHere();
        }
        $decision = $this->rules->decide($workspace, $service, $contact, $identity, 'chat');
        $paid = ChatSlots::paidHold($contactId, $service->id, $identity, $conversation?->id);
        if ($paid === null && ! $decision->allowed) {
            return $this->notAllowed($workspace, $contactId, $service, $decision);
        }
        $offer = ($after === null && $task !== null ? $this->booking->chosen($workspace, $contact, $service, $task) : null)
            ?? $this->slots->offer($workspace, $service, $decision, after: $after, paid: $paid)
            ?? ($after !== null ? $this->slots->offer($workspace, $service, $decision, paid: $paid,
                intro: ($paid === null ? $this->slots->tooLate($workspace, $service, $decision, $after) : null) ?? __('No hay más horarios después de esos.')) : null);

        if ($offer === null) {
            return $this->noSlots($workspace, $service, $paid === null ? $decision : null);
        }
        ChatTasks::offered($conversation?->id, $service->id, $offer['starts']);

        return ['text' => $offer['text'], 'interactive' => $offer['interactive']];
    }

    /** @return Reply */
    private function move(Workspace $workspace, string $contactId, string $appointmentId, CarbonImmutable $start, ?Conversation $conversation): array
    {
        $appointment = $this->own($contactId, $appointmentId);
        if ($appointment === null) {
            return ['text' => __('Esa cita ya no se puede cambiar. Si quieres, agendamos una nueva.')];
        }
        $service = BookingService::query()->findOrFail($appointment->service_id);
        if (CarbonImmutable::instance($appointment->starts_at)->equalTo($start)) {
            return ['text' => $this->confirmation($workspace, $service, $appointment, __('Tu cita ya está a esa hora.'))];
        }
        $about = ['service' => $service->name, 'when' => ChatSlots::when($workspace, $start), 'was' => ChatSlots::when($workspace, CarbonImmutable::instance($appointment->starts_at))];
        $asked = $this->permission($workspace, $contactId, $conversation, OwnThings::MOVE, MoveAppointmentRunner::data($appointment, $service, $start),
            __('Le pedí al equipo mover tu cita de :service para el :when.', $about), __('Quiere mover su cita de :service del :was para el :when.', $about));
        if ($asked !== null) {
            return $asked;
        }
        try {
            $this->change->reschedule($workspace, $appointment, $start, 'contact', confirmedInChat: true);
        } catch (SlotTaken) {
            return $this->takenMoving($workspace, $service, $start, $appointment);
        } catch (BookingBusy) {
            return self::busy(ChatBookingIds::reschedule($appointment->id, $start));
        } catch (PackageExpires $e) {
            return ['text' => $e->getMessage()]; // su paquete vence antes de esa hora (0.83.0)
        } catch (InvalidArgumentException) {
            return ['text' => __('Esa cita ya no se puede cambiar. Si quieres, agendamos una nueva.')];
        }

        return ['text' => AppointmentTexts::moved($workspace, $appointment->fresh() ?? $appointment, $service)];
    }

    /** @return Reply */
    private function cancel(Workspace $workspace, string $contactId, string $appointmentId, ?Conversation $conversation): array
    {
        $appointment = Appointment::query()->where('contact_id', $contactId)->find($appointmentId);
        if ($appointment === null) {
            return ['text' => __('No encontré esa cita.')];
        }
        $service = BookingService::query()->find($appointment->service_id);
        if ($appointment->status === 'cancelled') {
            // Volvió a tocar el botón: en qué quedó su pago (0.85.0).
            return ['text' => trim(__('Esa cita ya estaba cancelada.').' '.RefundPolicy::told($appointment, $service))];
        }
        $about = ['service' => $service !== null ? $service->name : __('tu servicio'), 'when' => ChatSlots::when($workspace, CarbonImmutable::instance($appointment->starts_at))];
        $asked = ! $appointment->isActive() ? null : $this->permission($workspace, $contactId, $conversation, OwnThings::CANCEL, CancelAppointmentRunner::data($appointment, $service),
            __('Le pedí al equipo cancelar tu cita de :service del :when.', $about), __('Quiere cancelar su cita de :service del :when.', $about));
        if ($asked !== null) {
            return $asked;
        }
        try {
            $this->change->cancel($workspace, $appointment, 'contact', confirmedInChat: true);
        } catch (InvalidArgumentException) {
            return ['text' => __('Esa cita ya no se puede cancelar.')];
        }

        return ['text' => AppointmentTexts::cancelled($workspace, $appointment->fresh() ?? $appointment, $service)];
    }

    /**
     * El negocio pidió que lo autorice el equipo, o que la IA no lo haga (0.90.0, `OwnThings`): se pide aquí mismo, sin un turno de la IA, y
     * ella vuelve a contarle cómo quedó. Null si se hace ya, como siempre.
     *
     * @param  array<string, mixed>  $values
     * @param  string  $told  qué se le dice cuando queda pedido
     * @param  string  $why  lo que quería, para la persona que sigue si no hay a quién pedírselo
     * @return Reply|null
     */
    private function permission(Workspace $workspace, string $contactId, ?Conversation $conversation, string $key, array $values, string $told, string $why): ?array
    {
        $mode = $conversation !== null ? OwnThings::mode(OwnThings::settingsOf($workspace->id, $conversation), $key) : 'customer';
        if ($conversation === null || in_array($mode, ['customer', 'alone'], true)) {
            return null;
        }
        $action = OwnThings::action($key, $mode);
        $runner = $this->runners->for($action);
        $asked = $mode === 'team' && $runner !== null
            ? TeamApproval::fromTap($workspace, $conversation, ActionCall::for($action, $values, Contact::withTrashed()->find($contactId), $conversation), $runner) : null;

        return match ($asked) {
            'asked' => ['text' => $told.' '.TeamApproval::wait($workspace)],
            'already' => ['text' => __('Ya se lo pedí al equipo.').' '.TeamApproval::wait($workspace)],
            'doing' => ['text' => __('El equipo ya lo autorizó y se está haciendo. En un momento te cuento cómo quedó.')],
            default => ['text' => __('Una persona del equipo te ayuda con tu cita en breve.'), 'handoff' => true, 'why' => $why],
        };
    }

    /** @return Reply */
    private function keep(Workspace $workspace, string $contactId, string $appointmentId, ?Conversation $conversation): array
    {
        $appointment = $this->own($contactId, $appointmentId);
        $service = $appointment !== null ? BookingService::query()->find($appointment->service_id) : null;
        if ($appointment === null || $service === null) {
            return ['text' => __('No encontré esa cita.')];
        }
        if ($conversation !== null) {
            // Si ya se lo había pedido al equipo (0.90.0), nadie la cancela después de esto.
            TeamApproval::calledOff($conversation, OwnThings::CANCEL, ['appointment' => $appointment->id]);
        }

        return ['text' => $this->confirmation($workspace, $service, $appointment, __('Perfecto, tu cita sigue en pie.'))];
    }

    /**
     * El horario se ocupó mientras elegía: los que siguen libres ese día o, si no quedan, los próximos.
     *
     * @return Reply
     */
    private function taken(Workspace $workspace, BookingService $service, CarbonImmutable $start, BookingDecision $decision, ?BookingHold $paid = null): array
    {
        $intro = __('Ese horario se acaba de ocupar.');
        $offer = $this->slots->offer($workspace, $service, $decision, $start->setTimezone(ChatSlots::timezone($workspace))->toDateString(), paid: $paid, intro: $intro)
            ?? $this->slots->offer($workspace, $service, $decision, paid: $paid, intro: $intro);

        return $offer !== null ? ['text' => $offer['text'], 'interactive' => $offer['interactive']] : $this->noSlots($workspace, $service, $paid === null ? $decision : null, $intro);
    }

    /**
     * Lo mismo al mover una cita: los horarios mueven esa cita, y si no queda ninguno, el enlace para cambiarla.
     *
     * @return Reply
     */
    private function takenMoving(Workspace $workspace, BookingService $service, CarbonImmutable $start, Appointment $appointment): array
    {
        $starts = $this->slots->find($workspace, $service, $start->setTimezone(ChatSlots::timezone($workspace))->toDateString(), moving: $appointment)
            ?: $this->slots->find($workspace, $service, moving: $appointment);
        $intro = __('Ese horario se acaba de ocupar.');
        if ($starts === []) {
            return ['text' => $intro.' '.__('Elige otro aquí: :url', ['url' => BookingSettings::manageUrl($workspace, (string) $appointment->manage_token).'?reprogramar=1'])];
        }
        $interactive = ChatSlots::interactive($workspace, $service, $starts, fn (CarbonImmutable $s) => ChatBookingIds::reschedule($appointment->id, $s), $intro.' '.__('Estos siguen libres:'));

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
    }

    /**
     * No puede agendar ese servicio (0.79.0). Si ya tiene su cita, se la recuerda; si no, sigue una persona. La regla no se le
     * dice: ni que es para otros clientes ni qué le falta.
     *
     * @return Reply
     */
    private function notAllowed(Workspace $workspace, string $contactId, BookingService $service, BookingDecision $decision): array
    {
        // Es de su paquete (0.83.0): se le dice hasta cuándo puede o que ya no le quedan.
        $package = $decision->lastPackage();
        if ($package !== null && $decision->reason === 'package_expires') {
            return ['text' => PackageTexts::tooLate($workspace, $package)];
        }
        if ($decision->reason === 'package_used') {
            return ['text' => __('Ya usaste todas tus sesiones. Si quieres agendar otra, escríbenos por aquí.')];
        }
        $next = $decision->reason === 'max_reached' ? Appointment::query()->where('contact_id', $contactId)->where('service_id', $service->id)
            ->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())->orderBy('starts_at')->first() : null;

        return $next !== null ? $this->already($workspace, $service, $next, __('Ya tienes tu cita.')) : self::notHere();
    }

    /** @return Reply */
    private static function notHere(): array
    {
        return ['text' => __('Ese servicio ya no se puede agendar por aquí. Una persona del equipo te ayuda en breve.'), 'handoff' => true];
    }

    /**
     * @param  BookingDecision|null  $decision  para decir hasta cuándo sirve su paquete, si es por eso (0.83.0)
     * @return Reply
     */
    private function noSlots(Workspace $workspace, BookingService $service, ?BookingDecision $decision, ?string $intro = null): array
    {
        $late = $decision !== null ? $this->slots->tooLate($workspace, $service, $decision) : null;
        if ($late !== null) {
            return ['text' => trim($intro.' '.$late.' '.__('Una persona del equipo te ayuda en breve.')), 'handoff' => true];
        }

        return ['text' => trim($intro.' '.__('Por ahora no hay más horarios libres para :service. Una persona del equipo te ayuda en breve.', ['service' => $service->name])), 'handoff' => true];
    }

    /**
     * Otra reserva tenía la agenda en ese momento (0.79.0): un botón para intentar la misma hora.
     *
     * @return Reply
     */
    private static function busy(string $retry): array
    {
        $interactive = WhatsAppInteractive::buttons(__('Hay varias reservas a la vez. Inténtalo de nuevo.'), [['id' => $retry, 'title' => __('Intentar otra vez')]]);

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
    }

    /**
     * Ya tenía esa cita: se le recuerda. Si era lo que pedía una acción del chat, también termina.
     *
     * @return Reply
     */
    private function already(Workspace $workspace, BookingService $service, Appointment $appointment, string $lead): array
    {
        return ['text' => $this->confirmation($workspace, $service, $appointment, $lead), 'ended' => 'booked', 'booking' => $appointment->id];
    }

    /** @return Reply */
    private function booked(Workspace $workspace, BookingService $service, Appointment $appointment, string $lead): array
    {
        return ['text' => $this->confirmation($workspace, $service, $appointment, $lead), 'ended' => 'booked', 'booking' => $appointment->id,
            'booked' => __('Agendó :service para el :when.', ['service' => $service->name, 'when' => ChatSlots::when($workspace, CarbonImmutable::instance($appointment->starts_at))])];
    }

    private function confirmation(Workspace $workspace, BookingService $service, Appointment $appointment, string $lead): string
    {
        return $lead.' '.ChatSlots::details($workspace, $service, $appointment);
    }

    private function own(string $contactId, string $appointmentId): ?Appointment
    {
        $appointment = Appointment::query()->where('contact_id', $contactId)->find($appointmentId);

        return $appointment !== null && $appointment->isActive() && $appointment->starts_at->isFuture() ? $appointment : null;
    }

    /** @param Reply $reply */
    private function reply(Workspace $workspace, string $contactId, Message $inbound, ?Conversation $conversation, array $reply): void
    {
        if (! isset($reply['text'])) {
            return; // ya salió («Aparté tu hora…»)
        }
        // Por el mismo canal de la conversación (WhatsApp, Messenger o Instagram): sin botones, el despachador numera las opciones.
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contactId, channel: $inbound->channel,
            kind: MessageKind::Service, sourceType: 'inbox',
            sourceId: $conversation?->id, context: array_filter(['text' => $reply['text'], 'interactive' => $reply['interactive'] ?? null]),
            idempotencyKey: 'bk:'.$inbound->id, channelAccountId: $conversation->channel_account_id ?? $inbound->channel_account_id,
        ));
        if ($conversation !== null && $result->sent() && $result->messageId !== null) {
            Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
            // Es la respuesta automática de la agenda del agente: en la bandeja sale como de la IA (0.8.0).
            $waited = isset($reply['handoff']) ? [] : Undelivered::waited($conversation->awaiting_since);
            $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now()]
                // Si sigue una persona, el chat sigue esperando respuesta (0.79.0).
                + (isset($reply['handoff']) ? [] : ['awaiting_since' => null, 'answered_at' => now()]))->save();
            ConversationEvent::record($workspace->id, $conversation->id, 'message', 'ai', ['message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text'] + $waited);
            Undelivered::check($result->messageId); // pudo fallar antes de llegar aquí (0.84.0)
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
        }
    }
}
