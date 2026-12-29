<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Tools\ActionTools;
use App\Domain\Intelligence\Ai\Agent\Tools\IdentityGate;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\PlusTax;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Las herramientas del agente para agendar en el chat (M18, auditoría §5.1 función 4).
 * El agente **ofrece**; nunca agenda, mueve ni cancela por su cuenta: las opciones salen
 * como botones o lista de WhatsApp con su respuesta (dentro de la ventana de 24 h) y la
 * cita se agenda, se mueve o se cancela cuando el cliente toca una (`ChatBookingReply`).
 * Así el modelo no puede inventar un horario ni cancelar por error.
 *
 * Donde el canal no muestra botones (WhatsApp no oficial, Messenger, Instagram) las mismas
 * opciones salen numeradas en el texto (el despachador las numera, ChannelCapabilities) y la
 * respuesta escrita —el número, el texto o la hora— vuelve como si la hubiera tocado
 * (NumberedOptions). En la prueba del panel (sin conversación real) dan el enlace de la página
 * de reservas o de la cita. Sin el módulo `bookings` o sin servicios activos, queda la
 * herramienta de antes que ofrece pasar con una persona.
 *
 * Desde la 0.79.0 cada herramienta trae solo lo que **esa** persona puede agendar y si se paga antes (`BookingRules`). El
 * modelo nunca ve un servicio que no le corresponde ni por qué, no aparta horas y no crea enlaces de pago: eso pasa al
 * tocar una opción. `my_appointments` trae también sus horas apartadas, así «¿ya entró mi pago?» se responde con un hecho.
 *
 * Mover y cancelar tienen su permiso (0.90.0, `OwnThings`). Como siempre, lo confirma el cliente con un toque; si el negocio lo cambia,
 * la IA lo hace en el momento o se lo pide al equipo (`ActionTools::own`), y apagada no tiene la herramienta. La cita y la hora las sigue
 * poniendo la agenda: el modelo solo dice cuál.
 */
final class BookingAgentTools
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly BookingRules $rules,
        private readonly ChatSlots $slots,
        private readonly DriverRegistry $drivers,
        private readonly BalanceAgentTool $balance,
        private readonly PackageAgentTools $packages,
        private readonly ActionTools $actions,
    ) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if (! $this->entitlements->allows($run->workspace, 'bookings') || ! BookingService::query()->where('active', true)->exists()) {
            return [new AiTool('book_appointment', 'Agendar una cita (servicios).', self::schema(['when' => ['type' => ['string', 'null']]]),
                fn (array $in) => ['available' => false, 'message' => 'Este negocio no agenda citas por aquí; ofrece pasar con una persona.'])];
        }

        // Lo que falta de una cita (0.82.0), solo si el negocio pide anticipos: si no, el agente ve lo mismo de siempre.
        $deposits = BalanceAgentTool::used();

        [$move, $cancel] = [OwnThings::mode($run->settings, OwnThings::MOVE), OwnThings::mode($run->settings, OwnThings::CANCEL)];

        return [$this->services($run), $this->offer($run), $this->mine($run, $deposits), ...($move !== OwnThings::OFF ? [$this->reschedule($run, $move)] : []),
            ...($cancel !== OwnThings::OFF ? [$this->cancel($run, $cancel)] : []), ...($deposits ? $this->balance->for($run) : []),
            // Los paquetes de sesiones (0.83.0), solo si el negocio los usa.
            ...$this->packages->for($run)];
    }

    private function services(AgentRun $run): AiTool
    {
        return new AiTool('list_booking_services', 'Los servicios que esta persona puede agendar, con su duración, lugar y si se pagan antes.', self::schema([]),
            function (array $in) use ($run): array {
                $offered = array_slice(array_values(array_filter($this->rules->offered($run->workspace, $run->contact, self::identity($run), 'chat'),
                    fn (array $o) => $o['decision']->allowed)), 0, 20);

                $rows = array_map(fn (array $o) => self::present($run->workspace, $o['service'], $o['decision']), $offered);

                return ['services' => $rows] + PlusTax::note(array_filter(array_column($rows, 'plus_tax')) !== [])
                    + ($offered === [] ? ['note' => 'No hay servicios que esta persona pueda agendar por aquí. No menciones otros ni digas por qué: sigue la conversación o pásala a una persona.'] : [])
                    + $this->webNote($run);
            });
    }

    /** @return array<string, mixed> */
    private static function present(Workspace $workspace, BookingService $s, BookingDecision $decision): array
    {
        return array_filter([
            'service_id' => $s->publicId(), 'name' => $s->name, 'duration_min' => $s->duration_min,
            'location' => __('booking.location.'.$s->location),
            'offer_when' => $s->offer_when !== null && trim($s->offer_when) !== '' ? mb_substr(trim($s->offer_when), 0, 300) : null,
            'description' => $s->description !== null ? mb_substr($s->description, 0, 300) : null,
        ] + ($payment = self::payment($workspace, $s, $decision)) + ['plus_tax' => $s->plus_tax && (float) ($payment['price'] ?? 0) > 0 ? true : null], fn ($v) => $v !== null);
    }

    /**
     * Lo que paga esa persona: `none` (no se cobra al agendar; el precio va como información), `before` (paga antes) o `free`
     * (se cobra, pero ella no lo paga: el precio no va). Con un anticipo (0.82.0), `price` es lo que vale, `deposit` lo que paga
     * para reservar y `pay_later` lo que queda: el modelo no hace ninguna cuenta. `package` (0.83.0): usa una sesión de su paquete, no
     * paga, `package_note` dice cuántas le quedan y `package_expires`, hasta cuándo puede agendar.
     *
     * @return array<string, mixed>
     */
    private static function payment(Workspace $workspace, BookingService $s, BookingDecision $decision): array
    {
        return match ($decision->payment) {
            'before' => (float) $decision->balance() > 0
                ? ['payment' => 'before', 'price' => $decision->total, 'deposit' => $decision->amount, 'pay_later' => $decision->balance(), 'currency' => $decision->currency, 'pay_within_min' => $decision->holdMinutes]
                : ['payment' => 'before', 'price' => $decision->amount, 'currency' => $decision->currency, 'pay_within_min' => $decision->holdMinutes],
            'free' => ['payment' => 'free'],
            'package' => ['payment' => 'package', 'package' => $decision->package()?->name, 'package_note' => ($package = $decision->package()) !== null ? PackageTexts::left($package) : null]
                + (($last = $decision->bookableUntil() !== null ? $decision->lastPackage() : null) !== null ? ['package_expires' => PackageTexts::expires($workspace, $last)] : []),
            default => ['payment' => 'none', 'price' => $s->price],
        };
    }

    /**
     * En el chat de la web no se sabe quién escribe: si dice que tiene un plan, pide su enlace personal, que le llega a los
     * datos que ya tiene el negocio. Con «Comprobar quién es» prendido (0.90.0), lo comprueba ahí mismo con un código.
     *
     * @return array<string, string>
     */
    private function webNote(AgentRun $run): array
    {
        if (self::identity($run) !== 'typed' || ! (BookingService::query()->where('active', true)
            ->where(fn (Builder $q) => $q->where('access', '!=', 'public')->orWhereNotNull('free_rule'))->exists() || $this->rules->packagesInUse())) {
            return [];
        }
        if ($run->conversation?->isMail() === true) {
            return ['identity_note' => 'Este correo no comprueba quién lo escribió y hay servicios que dependen de eso. Si dice que ya es cliente o que tiene un plan, una membresía o un paquete, no se lo confirmes: '
                .'pásala a una persona del equipo.'];
        }
        if ($run->identity() !== null) {
            return ['identity_note' => 'Todavía no sabemos quién escribe y hay servicios que dependen de eso. Si dice que ya es cliente o que tiene un plan, una membresía o un paquete, no se lo confirmes: usa '
                .IdentityGate::TOOL.' y, apenas lo compruebe, mira otra vez los servicios.'];
        }

        return ['personal_link_url' => BookingSettings::pageUrl($run->workspace, 'mi-enlace'),
            'personal_link_note' => 'En el chat de la web no sabemos quién escribe. Si dice que ya es cliente o que tiene un plan, una membresía o un paquete, no se lo confirmes: ofrécele pedir su enlace personal en personal_link_url o pásala a una persona.'];
    }

    private function offer(AgentRun $run): AiTool
    {
        return new AiTool('offer_appointment_slots',
            'Busca horarios libres de un servicio y se los ofrece a la persona como opciones para tocar. Úsala cuando quiera agendar; date (AAAA-MM-DD) y time (HH:MM, 24 h) si dijo un día u hora.',
            self::schema([
                'service_id' => ['type' => 'string', 'description' => 'ID del servicio (de list_booking_services)'],
                'date' => ['type' => ['string', 'null'], 'description' => 'Día pedido, AAAA-MM-DD en la zona del negocio'],
                'part_of_day' => ['type' => ['string', 'null'], 'enum' => [...ChatSlots::PARTS, null], 'description' => 'morning, afternoon o evening si la pidió'],
                'time' => ['type' => ['string', 'null'], 'description' => 'Hora pedida, HH:MM en 24 h'],
            ]),
            function (array $in) use ($run): array {
                $service = $this->service($in['service_id'] ?? null);
                $identity = self::identity($run);
                $decision = $this->rules->decide($run->workspace, $service, $run->contact, $identity, 'chat');
                $paid = $run->contact !== null ? ChatSlots::paidHold($run->contact->id, $service->id, $identity, $run->conversation?->id) : null;
                if ($paid === null && ! $decision->allowed) {
                    return $decision->reason === 'max_reached'
                        ? ['available' => false, 'reason' => 'max_reached', 'message' => 'Esta persona ya agendó este servicio las veces que se puede. Si tiene una cita próxima, sale en my_appointments. No le ofrezcas otra.']
                        : ['available' => false, 'reason' => 'not_available', 'message' => 'Esta persona no lo puede agendar por aquí. No digas por qué: ofrece lo que sale en list_booking_services o pásala a una persona.'];
                }
                // El enlace de la página, solo si ahí podría agendar lo mismo y pagando lo mismo.
                $page = $this->rules->decide($run->workspace, $service, null, 'typed', 'page');
                $extra = ['service' => $service->name] + ($paid !== null ? ['payment' => 'already_paid'] + self::split($paid) : self::payment($run->workspace, $service, $decision))
                    + ($paid === null && $page->allowed && $page->payment === $decision->payment ? ['booking_url' => BookingSettings::pageUrl($run->workspace, $service->slug)] : []);
                $offer = $this->slots->offer($run->workspace, $service, $decision, self::str($in['date'] ?? null), self::part($in['part_of_day'] ?? null), self::str($in['time'] ?? null), paid: $paid);
                if ($offer === null && isset($extra['package_expires'])) {
                    // Su paquete no alcanza (0.83.0): se le dice hasta cuándo sirve.
                    $late = $this->slots->tooLate($run->workspace, $service, $decision);

                    return ['available' => false, 'message' => $late !== null ? 'No quedan horarios antes de que venza su paquete: dile lo de package_limit tal cual y ofrécele hablar con una persona.'
                        : 'No hay horarios libres con eso. Su paquete solo sirve hasta la fecha de package_expires: ofrécele otro día antes de esa fecha.'] + ($late !== null ? ['package_limit' => $late] : []) + $extra;
                }
                if ($offer === null) {
                    return ['available' => false, 'message' => 'No hay horarios libres con eso. Ofrece otro día'.(isset($extra['booking_url']) ? ' o el enlace para ver todos.' : '.')] + $extra;
                }
                $note = match ($extra['payment']) {
                    'before' => isset($extra['deposit'])
                        ? ' Se reserva con un anticipo: dile cuánto cuesta (price), cuánto paga ahora (deposit) y cuánto queda para después (pay_later), y que, al elegir la hora, se la guardamos '.$decision->holdMinutes.' minutos y le llega el enlace para pagar el anticipo.'
                        : ' Se paga antes: dile cuánto cuesta y que, al elegir la hora, se la guardamos '.$decision->holdMinutes.' minutos y le llega el enlace para pagarla.',
                    'already_paid' => isset($extra['pay_later']) ? ' Ya pagó el anticipo (amount_paid) y sirve para la hora que elija: no se lo cobres otra vez. Le queda pay_later para después.'
                        : ' Su pago ya está hecho y sirve para la hora que elija: no le cobres otra vez.',
                    'package' => ' Usa una sesión de su paquete: no le cobres. Dile lo de package_note tal cual, sin calcular nada.',
                    default => '',
                };

                return $this->options($run, $offer['interactive'], $offer['starts'], $extra, $note);
            });
    }

    /** @param bool $deposits si el negocio pide anticipos: también dice lo que falta por pagar (0.82.0) */
    private function mine(AgentRun $run, bool $deposits): AiTool
    {
        return new AiTool('my_appointments', 'Las próximas citas de la persona de este chat (solo las suyas), las horas que tiene apartadas mientras paga y, de las que canceló hace poco, en qué quedó la devolución de su pago.'
            .($deposits ? ' También cuánto ha pagado y cuánto le falta (due) de las que reservó con un anticipo.' : ''), self::schema([]),
            function (array $in) use ($run, $deposits): array {
                if ($run->contact === null) {
                    return ['appointments' => []];
                }
                $held = $this->held($run, $run->contact->id);

                $out = ['appointments' => Appointment::query()->where('contact_id', $run->contact->id)
                    ->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())->orderBy('starts_at')->limit(5)->get()
                    ->map(fn (Appointment $a) => [
                        'appointment_id' => $a->publicId(),
                        'service' => (string) BookingService::query()->whereKey($a->service_id)->value('name'),
                        'when' => ChatSlots::when($run->workspace, CarbonImmutable::instance($a->starts_at)),
                        'confirmed' => $a->status === 'confirmed',
                    ] + array_filter(['package_note' => PackageTexts::position($a)]) + BalanceAgentTool::facts($run, $a))->values()->all()]
                    + ($deposits ? BalanceAgentTool::past($run, $run->contact->id) : []) + BalanceAgentTool::refunds($run, $run->contact->id);
                if ($deposits) {
                    $out['due_note'] = 'due es lo que falta por pagar de una cita: dilo tal cual, sin calcular nada. Si quiere pagarlo, usa '.BalanceAgentTool::NAME.'. Con due_status processing, la pasarela lo está procesando: que no pague otra vez.';
                }

                return $out
                    + ($held !== [] ? ['held' => $held, 'held_note' => 'Horas apartadas que todavía no son citas. waiting: falta el pago; comparte payment_link si lo pide y dile hasta cuándo se la guardamos; si no la quiere, no tiene que hacer nada. '
                        .'processing: la pasarela lo está procesando; le avisamos por aquí. paid_choose_time: ya pagó y su hora se ocupó; ofrécele horarios con offer_appointment_slots, sin cobrar otra vez.'] : []);
            });
    }

    /** @return list<array<string, string|null>> */
    private function held(AgentRun $run, string $contactId): array
    {
        $holds = ChatSlots::holdsOf($contactId, self::identity($run), $run->conversation?->id)
            ->where(fn (Builder $q) => $q->where('status', 'unplaced')->orWhere(fn (Builder $l) => $l->live()))->orderBy('created_at')->limit(5)->get();
        $out = [];
        foreach ($holds as $hold) {
            $service = BookingService::query()->find($hold->service_id);
            $link = $hold->payment_link_id !== null ? PaymentLink::query()->find($hold->payment_link_id) : null;
            $status = $hold->status === 'unplaced' ? 'paid_choose_time' : ($link?->processing_at !== null ? 'processing' : 'waiting');
            $out[] = array_filter([
                'service' => $service?->name, 'service_id' => $service?->publicId(), 'status' => $status,
                'when' => $status !== 'paid_choose_time' ? ChatSlots::when($run->workspace, CarbonImmutable::instance($hold->starts_at)) : null,
                ...self::split($hold) ?: ['price' => $hold->price], 'currency' => $hold->currency,
                'pay_before' => $status === 'waiting' ? ChatSlots::when($run->workspace, CarbonImmutable::instance($hold->pay_until)) : null,
                'payment_link' => $status === 'waiting' && $link?->status === 'pending' && $hold->pay_until->isFuture() ? $link->url : null,
            ], fn ($v) => $v !== null);
        }

        return $out;
    }

    /**
     * Una hora apartada con un anticipo (0.82.0): lo que vale, lo que se paga (o ya se pagó) para reservarla y lo que queda.
     * Vacío si se cobra todo.
     *
     * @return array<string, string|null>
     */
    private static function split(BookingHold $hold): array
    {
        return (float) $hold->balance() > 0
            ? ['price' => $hold->total, $hold->status === 'unplaced' ? 'amount_paid' : 'deposit' => $hold->price, 'pay_later' => $hold->balance()]
            : [];
    }

    /** @param  string  $mode  `customer`, como siempre: se mueve cuando toca un horario; `alone` y `team` (0.90.0), también si dijo día y hora */
    private function reschedule(AgentRun $run, string $mode): AiTool
    {
        $asks = $mode === 'customer';

        return new AiTool('reschedule_appointment', match ($mode) {
            'alone' => 'Mueve una cita de la persona. Con date y time, si esa hora está libre, la mueve en el momento: úsala así solo si la persona dijo el día y la hora. Si no, ofrece horarios y se mueve cuando toque uno.',
            'team' => 'Mover una cita de la persona: lo autoriza una persona del equipo antes de hacerse. Con date y time, si esa hora está libre, se lo pide al equipo; si no, ofrece horarios y se pide cuando toque uno.',
            default => 'Ofrece horarios nuevos para mover una cita de la persona; se mueve cuando toque uno. date y part_of_day si pidió un día o momento.',
        },
            self::schema([
                'appointment_id' => ['type' => 'string', 'description' => 'ID de la cita (de my_appointments)'],
                'date' => ['type' => ['string', 'null'], 'description' => 'Día pedido, AAAA-MM-DD'],
                'part_of_day' => ['type' => ['string', 'null'], 'enum' => [...ChatSlots::PARTS, null]],
            ] + ($asks ? [] : ['time' => ['type' => ['string', 'null'], 'description' => 'Hora pedida, HH:MM en 24 h']])),
            function (array $in) use ($run, $mode, $asks): array {
                $appointment = $this->appointment($run, $in['appointment_id'] ?? null);
                $service = BookingService::query()->findOrFail($appointment->service_id);
                $exact = $asks ? null : $this->exact($run, $service, $appointment, self::str($in['date'] ?? null), self::str($in['time'] ?? null));
                if ($exact !== null) {
                    return $exact->equalTo(CarbonImmutable::instance($appointment->starts_at)) ? ['ok' => true, 'note' => 'Su cita ya está a esa hora: díselo, no hay nada que mover.']
                        : $this->actions->own($run, OwnThings::action(OwnThings::MOVE, $mode), MoveAppointmentRunner::data($appointment, $service, $exact));
                }
                $starts = $this->slots->find($run->workspace, $service, self::str($in['date'] ?? null), self::part($in['part_of_day'] ?? null), moving: $appointment);
                $url = BookingSettings::manageUrl($run->workspace, (string) $appointment->manage_token).'?reprogramar=1';
                if ($starts === []) {
                    return ['available' => false, 'message' => 'No hay horarios libres con eso.', 'manage_url' => $url];
                }

                $interactive = ChatSlots::interactive($run->workspace, $service, $starts, fn (CarbonImmutable $s) => ChatBookingIds::reschedule($appointment->id, $s), __('Elige el horario que prefieras:'));

                return $this->options($run, $interactive, $starts,
                    ['service' => $service->name, 'current' => ChatSlots::when($run->workspace, CarbonImmutable::instance($appointment->starts_at)), 'manage_url' => $url],
                    settles: $mode !== 'team');
            });
    }

    /** La hora exacta que pidió, si está libre para esa cita. */
    private function exact(AgentRun $run, BookingService $service, Appointment $appointment, ?string $date, ?string $time): ?CarbonImmutable
    {
        if ($date === null || $time === null) {
            return null;
        }
        $wanted = rescue(fn () => CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, ChatSlots::timezone($run->workspace)), null, false);
        if (! $wanted instanceof CarbonImmutable) {
            return null;
        }
        if ($wanted->equalTo(CarbonImmutable::instance($appointment->starts_at))) {
            return $wanted; // ya está a esa hora
        }

        return collect($this->slots->find($run->workspace, $service, $date, 'any', $time, moving: $appointment))->first(fn (CarbonImmutable $s): bool => $s->equalTo($wanted));
    }

    /**
     * Sin preguntar (0.90.0): la cancela la IA, o se lo pide al equipo. Si pagó, la persona sabe antes qué pasa con eso.
     *
     * @return array<string, mixed>
     */
    private function cancelNow(AgentRun $run, Appointment $appointment, bool $knows, string $mode): array
    {
        $service = BookingService::query()->find($appointment->service_id);
        $refund = AppointmentTexts::ifCancels($appointment, $service);
        if ($refund !== null && ! $knows) {
            return ['ok' => false, 'needs_ok' => true, 'service' => $service?->name, 'when' => ChatSlots::when($run->workspace, CarbonImmutable::instance($appointment->starts_at)), 'refund' => $refund,
                'note' => 'Todavía no se ha cancelado. Dile lo de refund tal cual y pregúntale si aun así la cancela; si dice que sí, usa otra vez esta herramienta con customer_knows en true.'];
        }

        return $this->actions->own($run, OwnThings::action(OwnThings::CANCEL, $mode), CancelAppointmentRunner::data($appointment, $service));
    }

    /** @param  string  $permission  `customer`, como siempre: lo confirma con un botón; `alone` y `team` (0.90.0), `cancelNow` */
    private function cancel(AgentRun $run, string $permission): AiTool
    {
        if ($permission !== 'customer') {
            return new AiTool('cancel_appointment', $permission === 'alone'
                ? 'Cancela una cita de la persona en el momento. Úsala solo si dijo claramente que la quiere cancelar.'
                : 'Cancelar una cita de la persona: lo autoriza una persona del equipo antes de hacerse. Úsala solo si dijo claramente que la quiere cancelar.',
                self::schema(['appointment_id' => ['type' => 'string', 'description' => 'ID de la cita (de my_appointments)'],
                    'customer_knows' => ['type' => 'boolean', 'description' => 'true solo si ya le dijiste qué pasa con su pago o con la sesión de su paquete (refund) y respondió que sí la cancela']]),
                fn (array $in): array => $this->cancelNow($run, $this->appointment($run, $in['appointment_id'] ?? null), ($in['customer_knows'] ?? null) === true, $permission));
        }

        return new AiTool('cancel_appointment',
            'La persona quiere cancelar una cita: le pide que lo confirme con un botón. Se cancela solo cuando toque «Sí, cancelar».',
            self::schema(['appointment_id' => ['type' => 'string', 'description' => 'ID de la cita (de my_appointments)']]),
            function (array $in) use ($run): array {
                $appointment = $this->appointment($run, $in['appointment_id'] ?? null);
                $when = ChatSlots::when($run->workspace, CarbonImmutable::instance($appointment->starts_at));
                $booked = BookingService::query()->find($appointment->service_id);
                $service = (string) $booked?->name;
                // Una cita pagada (0.79.0): antes de confirmar sabe si se le devuelve.
                $refund = AppointmentTexts::ifCancels($appointment, $booked);
                $mode = $this->optionsMode($run);
                if ($mode === null) {
                    return ['service' => $service, 'when' => $when, 'manage_url' => BookingSettings::manageUrl($run->workspace, (string) $appointment->manage_token),
                        'note' => 'Este chat no muestra opciones: comparte manage_url para que la cancele ahí.'] + ($refund !== null ? ['refund' => $refund] : []);
                }
                $run->interactive = WhatsAppInteractive::buttons(__('¿Confirmas que cancelamos tu cita?'), [
                    ['id' => ChatBookingIds::cancel($appointment->id), 'title' => __('Sí, cancelar')],
                    ['id' => ChatBookingIds::keep($appointment->id), 'title' => __('No, mantenerla')],
                ], $refund);

                return ['service' => $service, 'when' => $when, 'delivery' => $mode] + ($refund !== null ? ['refund' => $refund] : []) + [
                    'note' => ($refund !== null ? 'Dile lo de refund antes de que confirme. ' : '').($mode === 'buttons'
                        ? 'Los botones «Sí, cancelar» y «No, mantenerla» van con tu respuesta: pregúntale si confirma, sin decir que ya se canceló.'
                        : 'Las opciones «1. Sí, cancelar» y «2. No, mantenerla» van numeradas con tu respuesta: pregúntale si confirma respondiendo el número, sin decir que ya se canceló ni repetir las opciones.')];
            });
    }

    /**
     * @param  array<string, mixed>  $interactive  las opciones ya armadas (`ChatSlots`)
     * @param  list<CarbonImmutable>  $starts
     * @param  array<string, mixed>  $extra
     * @param  string  $also  lo que además debe decir (el pago)
     * @param  bool  $settles  si con elegir ya queda; no, si lo autoriza el equipo (0.90.0)
     * @return array<string, mixed>
     */
    private function options(AgentRun $run, array $interactive, array $starts, array $extra, string $also = '', bool $settles = true): array
    {
        $labels = ChatSlots::labels($run->workspace, $starts);
        $mode = $this->optionsMode($run);
        if ($mode === null) {
            return ['available' => true, 'options' => $labels, 'delivery' => 'link'] + $extra
                + ['note' => 'Este chat no muestra opciones para elegir: menciona dos o tres horarios'.(isset($extra['booking_url']) || isset($extra['manage_url']) ? ' y comparte el enlace para reservar.' : '.').$also
                    // La prueba del panel no aparta horas ni crea enlaces de pago (0.79.0): dice qué habría pasado.
                    .($run->isTest && ($extra['payment'] ?? null) === 'before' ? ' Es una prueba: no se aparta nada ni se crea el enlace; en un chat real, al elegir la hora se aparta y le llega.' : '')];
        }
        $run->interactive = $interactive;
        unset($extra['booking_url'], $extra['manage_url']);
        if ($mode === 'numbered') {
            return ['available' => true, 'options' => $labels, 'delivery' => 'numbered'] + $extra
                + ['note' => 'Los horarios van numerados con tu respuesta (este chat no muestra botones): escribe una frase corta invitándola a responder con el número de su horario, sin repetir la lista ni inventar otros. '.($settles ? 'La cita queda cuando responda.' : 'Elegir no la mueve todavía: lo autoriza una persona del equipo.').$also];
        }

        return ['available' => true, 'options' => $labels, 'delivery' => ($interactive['type'] ?? '') === 'list' ? 'list' : 'buttons'] + $extra
            + ['note' => 'Las opciones van con tu respuesta para que la persona toque una: escribe una frase corta invitándola a elegir, sin repetir la lista ni inventar otros horarios. '.($settles ? 'La cita queda cuando toque su opción.' : 'Elegir no la mueve todavía: lo autoriza una persona del equipo.').$also];
    }

    /**
     * De dónde sabemos quién es (`BookingRules`): escribe desde su propio número o cuenta, salvo en el chat de la web, donde
     * pudo dejar los datos de otra persona. Ahí, solo si lo comprobó con un código (0.90.0); en un correo, si lo comprueba su firma (0.96.0).
     *
     * @return 'chat'|'typed'
     */
    private static function identity(AgentRun $run): string
    {
        return $run->knowsWho() ? 'chat' : 'typed';
    }

    /**
     * Cómo salen las opciones en esta conversación: `buttons` (WhatsApp con un proveedor que muestra botones),
     * `numbered` (cualquier otro chat: WhatsApp no oficial, Messenger, Instagram) o null (la prueba del panel).
     */
    private function optionsMode(AgentRun $run): ?string
    {
        if ($run->conversation === null || $run->isTest) {
            return null;
        }
        $account = ChannelAccount::query()->find($run->conversation->channel_account_id);
        if ($account === null || ! $account->holdsChats()) {
            return null;
        }

        return $account->channel === Channel::WhatsApp && $this->drivers->capabilitiesOf($account)->buttons ? 'buttons' : 'numbered';
    }

    private function service(mixed $id): BookingService
    {
        $service = is_string($id) ? BookingService::findByPublicId($id) : null;
        if ($service === null) {
            $active = BookingService::query()->where('active', true)->limit(2)->get();
            $service = $active->count() === 1 ? $active->first() : null;
        }
        if ($service === null || ! $service->active) {
            throw new InvalidArgumentException('Ese servicio no existe: usa un service_id de list_booking_services.');
        }

        return $service;
    }

    private function appointment(AgentRun $run, mixed $id): Appointment
    {
        $appointment = is_string($id) && $run->contact !== null ? Appointment::findByPublicId($id) : null;
        if ($appointment === null || $appointment->contact_id !== $run->contact?->id || ! $appointment->isActive() || $appointment->starts_at->isPast()) {
            throw new InvalidArgumentException('Esa cita no es de esta persona o ya pasó: usa my_appointments.');
        }

        return $appointment;
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /** @return 'any'|'morning'|'afternoon'|'evening' */
    private static function part(mixed $v): string
    {
        return match ($v) {
            'morning' => 'morning', 'afternoon' => 'afternoon', 'evening' => 'evening', default => 'any',
        };
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}
