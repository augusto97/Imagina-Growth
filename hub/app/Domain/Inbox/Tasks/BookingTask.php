<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Los pasos de «Agendar una cita» (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4.2 y §8.6): si no se eligió el
 * servicio, la persona lo escoge; después, los horarios. Aquí solo se entiende lo que escribe: los toques en un servicio, un
 * horario o «Ver otros días» (`bk1:`) los atiende `ChatBookingReply`, haya o no una acción. Nunca agenda por un texto: le
 * muestra ese horario para que lo toque.
 */
final class BookingTask
{
    public const SERVICE = 'service';

    public const TIME = 'time';

    public function __construct(private readonly BookingRules $rules, private readonly ChatSlots $slots, private readonly TaskReplyReader $reader) {}

    /**
     * El primer mensaje: los horarios del servicio o, si lo elige la persona, los servicios que puede agendar (con uno solo,
     * de una vez sus horarios). Null si no hay nada que ofrecerle.
     *
     * @param  string|null  $date  `soon`, `week` o `AAAA-MM-DD`
     */
    public function open(Workspace $workspace, Contact $contact, ?BookingService $service, ?string $date, string $part): ?TaskTurn
    {
        $data = ['service' => $service?->id, 'date' => $date ?? 'soon', 'part' => $part, 'offered' => 0, 'starts' => []];
        if ($service === null) {
            $offered = $this->offered($workspace, $contact);
            if (count($offered) !== 1) {
                $ask = ChatSlots::services($offered);

                return $ask !== null ? TaskTurn::ask($ask['text'], $ask['interactive'], self::SERVICE, $data) : null;
            }
            $service = $offered[0]['service'];
        }

        return $this->times($workspace, $contact, $service, $data, self::wanted($data, CarbonImmutable::now()->setTimezone(ChatTasks::timezone($workspace))));
    }

    /**
     * Tocó un servicio de las opciones (`ChatBookingReply`): sus horarios para cuando eligió el asesor, o null si no le toca a
     * la acción (ya se le habían mostrado horarios).
     *
     * @return array{text: string, interactive: array<string, mixed>, starts: list<CarbonImmutable>}|null
     */
    public function chosen(Workspace $workspace, Contact $contact, BookingService $service, ChatTask $task): ?array
    {
        $data = (array) $task->data;
        $turn = $task->step === self::SERVICE
            ? $this->times($workspace, $contact, $service, $data, self::wanted($data, CarbonImmutable::now()->setTimezone(ChatTasks::timezone($workspace)))) : null;

        return $turn?->text !== null && $turn->interactive !== null ? ['text' => $turn->text, 'interactive' => $turn->interactive, 'starts' => self::starts($turn->data)] : null;
    }

    /** @param array<string, mixed> $data */
    public function answer(Workspace $workspace, Contact $contact, array $data, string $step, TaskReply $reply): TaskTurn
    {
        $now = CarbonImmutable::now()->setTimezone(ChatTasks::timezone($workspace));
        $service = is_string($data['service'] ?? null) ? BookingService::query()->find($data['service']) : null;
        $asksService = $step === self::SERVICE || $service === null;
        if ($reply->text === '') {
            return $this->unclear($workspace, $contact, $service, $data, $asksService, $reply->unheard);
        }
        $clear = TaskReplyReader::clear($reply->text);
        if ($clear !== null) {
            return TaskTurn::end($clear === 'person' ? 'asked_person' : 'not_now', $data);
        }
        $offered = $asksService ? $this->offered($workspace, $contact) : [];
        $picked = $asksService ? self::named($offered, $reply->text) : $service;
        // «El viernes no puedo»: el día que nombra es el que no quiere. Lo entiende la IA o, sin ella, ve los que siguen.
        $refuses = SpokenMoment::refuses($reply->text);
        $when = $refuses ? null : SpokenMoment::read($reply->text, $now);
        if ($picked !== null && ($when !== null || $asksService)) {
            return $this->times($workspace, $contact, $picked, $data, $when ?? self::wanted($data, $now)) ?? $this->none($workspace, $contact, $picked, $data);
        }
        $names = $asksService ? array_map(fn (array $o) => (string) $o['service']->name, $offered) : [];
        $read = $this->reader->ai($workspace, $asksService ? __('¿Qué necesitas agendar? Elige una opción:') : __('¿Cuándo te sirve la cita de :service?', ['service' => (string) $service?->name]), $names, $reply->text);
        $end = self::ending($read['intent'] ?? null);
        if ($end !== null) {
            return TaskTurn::end($end, $data);
        }
        $picked ??= $read !== null && $read['value'] !== null ? self::named($offered, $read['value']) : null;
        $when = $read['moment'] ?? ($refuses ? new SpokenMoment(others: true) : null);
        if ($picked !== null && ($when !== null || $asksService)) {
            return $this->times($workspace, $contact, $picked, $data, $when ?? self::wanted($data, $now)) ?? $this->none($workspace, $contact, $picked, $data);
        }

        return $this->unclear($workspace, $contact, $service, $data, $asksService);
    }

    /**
     * Le ofrecimos una sola hora y dijo «sí»: es como tocarla. Devuelve el ID de esa opción (`bk1:`), o null.
     *
     * @param  array<string, mixed>  $data
     */
    public static function accepted(Contact $contact, array $data, TaskReply $reply): ?string
    {
        $starts = self::starts($data);
        if (count($starts) !== 1 || ! is_string($data['service'] ?? null) || ! $starts[0]->isFuture() || ! TaskReplyReader::accepts($reply->text)) {
            return null;
        }
        $paid = self::paid($contact, $data['service']);

        return $paid !== null ? ChatBookingIds::usePayment($paid->id, $starts[0]) : ChatBookingIds::book($data['service'], $starts[0]);
    }

    /**
     * Lo que eligió el asesor en «¿Para cuándo?», para los primeros horarios que vea la persona.
     *
     * @param  array<string, mixed>  $data
     */
    public static function wanted(array $data, CarbonImmutable $now): SpokenMoment
    {
        $date = (string) ($data['date'] ?? 'soon');
        $part = in_array($data['part'] ?? null, ChatSlots::PARTS, true) ? $data['part'] : 'any';
        if ($date === 'week') {
            $today = $now->startOfDay();

            return new SpokenMoment($today->toDateString(), $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek()->toDateString(), $part);
        }

        return new SpokenMoment($date !== 'soon' && $date >= $now->toDateString() ? $date : null, null, $part);
    }

    /**
     * Los horarios que se le acaban de mostrar.
     *
     * @param  array<string, mixed>  $data
     * @param  list<CarbonImmutable>  $starts
     * @return array<string, mixed>
     */
    public static function remember(array $data, string $serviceId, array $starts, ?string $day = null): array
    {
        return ['service' => $serviceId, 'offered' => count($starts), 'starts' => array_map(fn (CarbonImmutable $s) => $s->getTimestamp(), $starts), 'day' => $day] + $data;
    }

    /**
     * Los horarios para ese momento o, si no hay, los más cercanos. Null si no queda ninguno.
     *
     * @param  array<string, mixed>  $data
     */
    private function times(Workspace $workspace, Contact $contact, BookingService $service, array $data, SpokenMoment $when): ?TaskTurn
    {
        $decision = $this->rules->decide($workspace, $service, $contact, 'team', 'chat');
        $paid = self::paid($contact, $service->id);
        if ($paid === null && ! $decision->allowed) {
            return null;
        }
        $tz = ChatTasks::timezone($workspace);
        $starts = self::starts($data);
        // «En la tarde», después de ver los horarios del viernes, es el viernes en la tarde.
        $day = $when->date ?? (($when->time !== null || $when->part !== 'any') && is_string($data['day'] ?? null) ? $data['day'] : null);
        $from = $day !== null ? CarbonImmutable::parse($day, $tz)->startOfDay() : null;
        $offer = match (true) {
            $when->others && $starts !== [] => $this->slots->offer($workspace, $service, $decision, after: $starts[count($starts) - 1], paid: $paid)
                ?? $this->slots->offer($workspace, $service, $decision, paid: $paid,
                    intro: ($paid === null ? $this->slots->tooLate($workspace, $service, $decision, $starts[count($starts) - 1]) : null) ?? (string) __('No hay más horarios después de esos.')),
            $when->until !== null && $from !== null => $this->pick($workspace, $service, $decision, $paid, $from, CarbonImmutable::parse($when->until, $tz), $when->part),
            $from === null && $when->time !== null => $this->pick($workspace, $service, $decision, $paid, null, null, 'any', $when->time),
            default => $this->slots->offer($workspace, $service, $decision, $day, $when->part, $when->time, paid: $paid),
        };
        // No hay justo en ese momento: los que siguen, y se dice.
        $asked = $from !== null || $when->time !== null || $when->part !== 'any';
        $offer ??= $asked && $from !== null && $when->until === null && $when->part !== 'any'
            ? $this->slots->offer($workspace, $service, $decision, $day, paid: $paid, intro: (string) __('A esa hora no tengo horarios libres ese día.')) : null;
        $none = $asked ? (string) __('Para ese momento no tengo horarios libres. Estos son los más cercanos.') : null;
        $offer ??= ($from !== null && $from->isFuture() ? $this->slots->offer($workspace, $service, $decision, after: $from, paid: $paid, intro: $none) : null)
            ?? $this->slots->offer($workspace, $service, $decision, paid: $paid, intro: $none);
        if ($offer === null) {
            return null;
        }
        $single = $day !== null && $when->until === null ? $day : null;

        return TaskTurn::ask($offer['text'], $offer['interactive'], self::TIME, self::remember($data, $service->id, $offer['starts'], $single));
    }

    /**
     * Los horarios entre dos días («esta semana») o a una hora sin día («a las 3»): `ChatSlots::offer` busca por un día o
     * desde ahora.
     *
     * @param  'any'|'morning'|'afternoon'|'evening'  $part
     * @return array{text: string, interactive: array<string, mixed>, starts: list<CarbonImmutable>}|null
     */
    private function pick(Workspace $workspace, BookingService $service, BookingDecision $decision, ?BookingHold $paid, ?CarbonImmutable $from, ?CarbonImmutable $until, string $part, ?string $time = null): ?array
    {
        $after = CarbonImmutable::now()->addMinutes($decision->payment === 'before' && $paid === null ? $decision->holdMinutes : 0);
        $after = $from !== null ? $after->max($from->subSecond()) : $after;
        $starts = $this->slots->find($workspace, $service, null, $part, max: $time !== null ? 500 : ChatSlots::PER_OFFER, perDay: $time !== null ? 100 : null, after: $after, until: $paid === null ? $decision->bookableUntil() : null);
        $tz = ChatTasks::timezone($workspace);
        $starts = array_slice(array_values(array_filter($starts, fn (CarbonImmutable $s) => ($until === null || $s->lessThan($until)) && ($time === null || $s->setTimezone($tz)->format('H:i') === $time))), 0, ChatSlots::PER_OFFER);
        if ($starts === []) {
            return null;
        }
        $interactive = $this->options($workspace, $service, $starts, $paid, ChatSlots::intro($service, $decision, $paid, count($starts) === 1 ? ChatSlots::when($workspace, $starts[0]) : null));

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive, 'starts' => $starts];
    }

    /**
     * @param  non-empty-list<CarbonImmutable>  $starts
     * @return array<string, mixed>
     */
    private function options(Workspace $workspace, BookingService $service, array $starts, ?BookingHold $paid, string $body): array
    {
        return ChatSlots::interactive($workspace, $service, $starts,
            fn (CarbonImmutable $s) => $paid !== null ? ChatBookingIds::usePayment($paid->id, $s) : ChatBookingIds::book($service->id, $s),
            $body, ChatBookingIds::more($service->id, $starts[count($starts) - 1]));
    }

    /**
     * No se entendió: las mismas opciones otra vez (en un canal con números, solo valen si fueron lo último que salió).
     *
     * @param  array<string, mixed>  $data
     */
    private function unclear(Workspace $workspace, Contact $contact, ?BookingService $service, array $data, bool $asksService, bool $unheard = false): TaskTurn
    {
        $lead = $unheard ? __('¿Me lo escribes, por favor?') : null;
        if ($asksService) {
            $ask = ChatSlots::services($this->offered($workspace, $contact), $lead ?? __('No te entendí bien.'));

            return $ask !== null ? TaskTurn::unclear($ask['text'], $ask['interactive'], $data) : $this->none($workspace, $contact, $service, $data);
        }
        $text = $lead ?? __('No te entendí bien. Toca uno de los horarios o dime qué día te sirve.');
        $starts = array_values(array_filter(self::starts($data), fn (CarbonImmutable $s) => $s->isFuture()));
        if ($service === null || $starts === []) {
            return TaskTurn::unclear($text, null, $data);
        }
        $interactive = $this->options($workspace, $service, $starts, self::paid($contact, $service->id), $text);

        return TaskTurn::unclear(WhatsAppInteractive::asText($interactive), $interactive, $data);
    }

    /** @param array<string, mixed> $data */
    private function none(Workspace $workspace, Contact $contact, ?BookingService $service, array $data): TaskTurn
    {
        // Su paquete vence antes del siguiente horario (0.83.0): se le dice hasta cuándo sirve.
        $late = $service !== null && self::paid($contact, $service->id) === null ? $this->slots->tooLate($workspace, $service, $this->rules->decide($workspace, $service, $contact, 'team', 'chat')) : null;

        return TaskTurn::person($late !== null ? $late.' '.__('Una persona del equipo te ayuda en breve.') : ($service !== null
            ? __('Por ahora no hay más horarios libres para :service. Una persona del equipo te ayuda en breve.', ['service' => $service->name])
            : __('Por ahora no hay horarios libres. Una persona del equipo te ayuda en breve.')), $data);
    }

    /** @return list<array{service: BookingService, decision: BookingDecision}> */
    private function offered(Workspace $workspace, Contact $contact): array
    {
        return array_values(array_filter($this->rules->offered($workspace, $contact, 'team', 'chat'), fn (array $o) => $o['decision']->allowed));
    }

    /**
     * El servicio que nombró: el único cuyo nombre está en lo que escribió, que contiene lo que escribió («soporte») o que
     * comparte con él sus palabras («la asesoría para mi página web»).
     *
     * @param  list<array{service: BookingService, decision: BookingDecision}>  $offered
     */
    private static function named(array $offered, string $text): ?BookingService
    {
        $said = LeadBrief::normalize($text);
        $full = array_values(array_filter($offered, fn (array $o) => LeadBrief::containsWords($text, (string) $o['service']->name)));
        $part = mb_strlen($said) >= 4 ? array_values(array_filter($offered, fn (array $o) => LeadBrief::containsWords((string) $o['service']->name, $text))) : [];

        return match (true) {
            count($full) === 1 => $full[0]['service'],
            $full === [] && count($part) === 1 => $part[0]['service'],
            $full === [] && $part === [] => self::alike($offered, $said),
            default => null,
        };
    }

    /**
     * El único con el que lo que escribió comparte palabras, si son la mayoría de las suyas; si nombra algo de dos, no se
     * adivina.
     *
     * @param  list<array{service: BookingService, decision: BookingDecision}>  $offered
     */
    private static function alike(array $offered, string $said): ?BookingService
    {
        $words = fn (string $text): array => array_diff(array_filter(explode(' ', LeadBrief::normalize($text)), fn (string $w) => mb_strlen($w) >= 3),
            ['para', 'por', 'con', 'una', 'uno', 'los', 'las', 'del', 'que', 'mis', 'sus', 'tus']);
        $mine = $words($said);
        $found = array_values(array_filter($offered, fn (array $o) => array_intersect($words((string) $o['service']->name), $mine) !== []));
        $name = count($found) === 1 ? $words((string) $found[0]['service']->name) : [];

        return $name !== [] && count(array_intersect($name, $mine)) * 2 > count($name) ? $found[0]['service'] : null;
    }

    /** Su pago por ese servicio que se quedó sin hora, si tiene uno: lo inició un asesor, así que ya se sabe quién es. */
    private static function paid(Contact $contact, string $serviceId): ?BookingHold
    {
        return ChatSlots::paidHold($contact->id, $serviceId, 'team', null);
    }

    /** El motivo con el que termina según lo que entendió la IA, o null si sigue. */
    public static function ending(?string $intent): ?string
    {
        return ['person' => 'asked_person', 'not_now' => 'not_now', 'upset' => 'upset', 'other' => 'other_topic'][$intent ?? ''] ?? null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<CarbonImmutable>
     */
    private static function starts(array $data): array
    {
        return array_map(fn ($s) => CarbonImmutable::createFromTimestampUTC((int) $s), array_values((array) ($data['starts'] ?? [])));
    }
}
