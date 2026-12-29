<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Actions\AppointmentNotifier;
use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageReturn;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Los horarios que el agente ofrece en el chat (M18, auditoría §5.1 función 4): salen de
 * `SlotFinder` con las reglas de la agenda (horario por persona, festivos, citas y su
 * margen, Google Calendar, anticipación mínima y máximo de días), en la zona horaria del
 * negocio, y se arman como botones (hasta 3) o como lista por día (hasta 10 filas), con
 * los límites de WhatsAppInteractive.
 *
 * Sin fecha: los próximos días, hasta 3 horarios por día y separados al menos una hora (o
 * lo que dura el servicio). Con fecha: hasta 10 de ese día. Con hora exacta: esa, si está
 * libre; si no, las más cercanas de ese día.
 *
 * Desde la 0.79.0 el mensaje para agendar (`offer`) termina siempre en «Ver otros días» (`bk1:m:`) y dice si se paga antes
 * y cuánto, con lo que decidió `BookingRules`. Lo usan el agente, `ChatBookingReply` y las acciones del chat. A quien usa un
 * paquete (0.83.0) no se le ofrece nada después de que vence; si por eso no queda ninguno, `tooLate` lo dice.
 */
final class ChatSlots
{
    public const PARTS = ['any', 'morning', 'afternoon', 'evening'];

    /** Los horarios de un mensaje: la última fila de la lista es «Ver otros días» (0.79.0). */
    public const PER_OFFER = WhatsAppInteractive::LIST_MAX_ROWS - 1;

    private const SEARCH_DAYS = 14;

    /** «Ver otros días» busca más lejos: puede haber un cierre largo en medio (0.79.0). */
    private const MORE_DAYS = 45;

    public function __construct(private readonly SlotFinder $finder) {}

    /**
     * El mensaje con los horarios libres de un servicio para agendar (0.79.0): el texto, las opciones para tocar y las horas
     * que lleva. Null si no hay ninguna con lo que se pidió. La última opción es «Ver otros días».
     *
     * @param  BookingDecision  $decision  lo que dijo `BookingRules` para esa persona: con `before`, el texto dice cuánto cuesta y que se paga antes
     * @param  'any'|'morning'|'afternoon'|'evening'  $part
     * @param  CarbonImmutable|null  $after  solo horas después de esa («Ver otros días»)
     * @param  BookingHold|null  $paid  su pago que se quedó sin hora (`paidHold`): las opciones lo usan y no se cobra otra vez
     * @param  string|null  $intro  una frase antes («Ese horario se acaba de ocupar.»)
     * @return array{text: string, interactive: array<string, mixed>, starts: list<CarbonImmutable>}|null
     */
    public function offer(Workspace $workspace, BookingService $service, BookingDecision $decision, ?string $date = null, string $part = 'any', ?string $time = null,
        ?CarbonImmutable $after = null, ?BookingHold $paid = null, ?string $intro = null): ?array
    {
        // Lo que se paga antes empieza cuando ya se acabó el tiempo para pagar: si no, la hora llegaría sin el pago.
        $earliest = $decision->payment === 'before' && $paid === null ? CarbonImmutable::now()->addMinutes($decision->holdMinutes) : null;
        $after = $after !== null && $earliest !== null ? $after->max($earliest) : ($after ?? $earliest);
        $starts = $this->find($workspace, $service, $date, $part, $time, max: self::PER_OFFER, after: $after, until: $paid === null ? $decision->bookableUntil() : null);
        if ($starts === []) {
            return null;
        }
        $body = trim($intro.' '.self::intro($service, $decision, $paid, count($starts) === 1 ? self::when($workspace, $starts[0]) : null));
        $interactive = self::interactive($workspace, $service, $starts,
            fn (CarbonImmutable $s) => $paid !== null ? ChatBookingIds::usePayment($paid->id, $s) : ChatBookingIds::book($service->id, $s),
            $body, ChatBookingIds::more($service->id, $starts[count($starts) - 1]), match (true) {
                $paid === null => self::about($service, $decision),
                (float) $paid->balance() > 0 => __('ya pagaste :amount', ['amount' => self::money($paid->price, $paid->currency)]),
                default => __('ya está pagada'),
            });

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive, 'starts' => $starts];
    }

    /**
     * Lo que se le dice si no hay más horarios porque su paquete vence antes del siguiente (0.83.0); null si es por otra cosa.
     *
     * @param  CarbonImmutable|null  $after  la última hora que ya vio («Ver otros días»)
     */
    public function tooLate(Workspace $workspace, BookingService $service, BookingDecision $decision, ?CarbonImmutable $after = null): ?string
    {
        [$until, $package] = [$decision->bookableUntil(), $decision->lastPackage()];
        $next = $until !== null && $package !== null ? $this->find($workspace, $service, max: 1, after: $after ?? CarbonImmutable::now()) : [];

        return $package === null || $next === [] || ! $next[0]->greaterThan($until) ? null
            : ($after !== null ? PackageTexts::noMoreBefore($workspace, $package) : PackageTexts::noneBefore($workspace, $package));
    }

    /**
     * «¿Qué necesitas agendar?» (0.79.0): los servicios que esa persona puede agendar, para tocar uno (`bk1:s:`). Null si
     * no hay ninguno.
     *
     * @param  list<array{service: BookingService, decision: BookingDecision}>  $offered  de `BookingRules::offered`
     * @return array{text: string, interactive: array<string, mixed>}|null
     */
    public static function services(array $offered, ?string $intro = null): ?array
    {
        $offered = array_slice(array_values(array_filter($offered, fn (array $o) => $o['decision']->allowed)), 0, WhatsAppInteractive::LIST_MAX_ROWS);
        if ($offered === []) {
            return null;
        }
        $body = trim($intro.' '.__('¿Qué necesitas agendar? Elige una opción:'));
        $names = array_map(fn (array $o) => (string) $o['service']->name, $offered);
        $fit = count($names) <= WhatsAppInteractive::BUTTONS_MAX && count(array_unique($names)) === count($names)
            && max(array_map('mb_strlen', $names)) <= WhatsAppInteractive::BUTTON_TITLE;
        // Con algo que se paga, siempre la lista: el botón no tiene dónde decir cuánto cuesta.
        $interactive = $fit && ! in_array('before', array_map(fn (array $o) => $o['decision']->payment, $offered), true)
            ? WhatsAppInteractive::buttons($body, array_map(fn (array $o) => ['id' => ChatBookingIds::service($o['service']->id), 'title' => (string) $o['service']->name], $offered))
            : WhatsAppInteractive::list($body, __('Ver opciones'), [['rows' => array_map(function (array $o): array {
                $name = (string) $o['service']->name;
                $about = self::about($o['service'], $o['decision']);

                return ['id' => ChatBookingIds::service($o['service']->id), 'title' => $name,
                    'description' => mb_strlen($name) > WhatsAppInteractive::ROW_TITLE ? $about.' · '.$name : $about];
            }, $offered)]]);

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
    }

    /**
     * El pago de esa persona por ese servicio que se quedó sin hora (0.79.0), o null: con él elige otra sin volver a pagar.
     *
     * @param  'chat'|'team'|'typed'  $identity  con `typed` (el chat de la web) solo vale el que nació en ese mismo chat
     */
    public static function paidHold(string $contactId, string $serviceId, string $identity, ?string $conversationId): ?BookingHold
    {
        return self::holdsOf($contactId, $identity, $conversationId)->where('service_id', $serviceId)->where('status', 'unplaced')->orderBy('created_at')->first();
    }

    /**
     * Las horas apartadas que se le pueden mostrar a quien escribe (0.79.0). En el chat de la web pudo escribir el correo de
     * otra persona: solo las de ese mismo chat.
     *
     * @param  'chat'|'team'|'typed'  $identity
     * @return Builder<BookingHold>
     */
    public static function holdsOf(string $contactId, string $identity, ?string $conversationId): Builder
    {
        return BookingHold::query()->where('contact_id', $contactId)
            ->when($identity === 'typed', fn (Builder $q) => $q->where('conversation_id', $conversationId ?? ''));
    }

    /** «$80.000»: el dinero como lo escribe el resto del chat. */
    public static function money(?string $amount, ?string $currency): string
    {
        return OrderActions::money((string) $amount, (string) ($currency ?: 'COP'));
    }

    /**
     * @param  'any'|'morning'|'afternoon'|'evening'  $part
     * @param  CarbonImmutable|null  $after  solo inicios después de ese (0.79.0)
     * @param  CarbonImmutable|null  $until  solo inicios hasta ese: su paquete vence (0.83.0). Al mover una cita de un paquete sale solo
     * @return list<CarbonImmutable> inicios en UTC
     */
    public function find(Workspace $workspace, BookingService $service, ?string $date = null, string $part = 'any', ?string $time = null, ?Appointment $moving = null, int $max = WhatsAppInteractive::LIST_MAX_ROWS, ?int $perDay = null, ?CarbonImmutable $after = null, ?CarbonImmutable $until = null): array
    {
        $tz = self::timezone($workspace);
        $now = CarbonImmutable::now();
        $day = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::parse($date, $tz)->startOfDay() : null;
        if ($day !== null && $day->lessThan($now->setTimezone($tz)->startOfDay())) {
            $day = null; // una fecha pasada: se buscan los próximos días
        }
        $from = $day ?? ($after !== null ? $after->max($now) : $now)->setTimezone($tz)->startOfDay();
        $finder = $moving !== null ? $this->finder->ignoring($moving) : $this->finder;
        $until ??= $moving !== null ? PackageReturn::movableUntil($moving) : null;
        $slots = $finder->slots($workspace, $service, $from, $day !== null ? 1 : ($after !== null ? self::MORE_DAYS : self::SEARCH_DAYS), $moving !== null ? $this->finder->keeper($service, $moving->staff_id) : null, $now);

        $starts = [];
        foreach ($slots as $slot) {
            $local = $slot['start']->setTimezone($tz);
            if (! self::inPart($local, $part) || ($after !== null && ! $slot['start']->greaterThan($after)) || ($until !== null && $slot['start']->greaterThan($until))) {
                continue;
            }
            $starts[$slot['start']->getTimestamp()] = $slot['start'];
        }
        ksort($starts);
        $starts = array_values($starts);

        if ($time !== null && preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m) === 1 && $day !== null) {
            $wanted = $day->setTime((int) $m[1], (int) $m[2]);
            foreach ($starts as $s) {
                if ($s->equalTo($wanted)) {
                    return [$s];
                }
            }
            usort($starts, fn (CarbonImmutable $a, CarbonImmutable $b) => abs($a->getTimestamp() - $wanted->getTimestamp()) <=> abs($b->getTimestamp() - $wanted->getTimestamp()));
            $near = array_slice($starts, 0, 3);
            usort($near, fn (CarbonImmutable $a, CarbonImmutable $b) => $a->getTimestamp() <=> $b->getTimestamp());

            return $near;
        }

        $gap = max(60, min(180, $service->duration_min)) * 60;
        // Sin fecha, 3 por día; el formulario de agendar (0.52.0) pide más por día porque se elige de un desplegable.
        $perDay = $day !== null ? $max : ($perDay ?? 3);
        $out = [];
        $count = [];
        $last = [];
        foreach ($starts as $s) {
            $key = $s->setTimezone($tz)->toDateString();
            if (($count[$key] ?? 0) >= $perDay || (isset($last[$key]) && $s->getTimestamp() - $last[$key] < $gap)) {
                continue;
            }
            $out[] = $s;
            $count[$key] = ($count[$key] ?? 0) + 1;
            $last[$key] = $s->getTimestamp();
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /**
     * Las opciones como botones (1 a 3) o como lista por día. `ids` arma el ID de cada horario.
     *
     * @param  list<CarbonImmutable>  $starts
     * @param  callable(CarbonImmutable): string  $ids
     * @param  string|null  $more  el ID de «Ver otros días», que va de última (0.79.0); null: sin esa opción
     * @param  string|null  $about  lo que dice cada fila debajo de la hora («60 min · $80.000, se paga antes»); null: la duración
     * @return array<string, mixed>
     */
    public static function interactive(Workspace $workspace, BookingService $service, array $starts, callable $ids, string $body, ?string $more = null, ?string $about = null): array
    {
        $about ??= __(':min min', ['min' => $service->duration_min]);
        $tz = self::timezone($workspace);
        if (count($starts) + ($more !== null ? 1 : 0) <= WhatsAppInteractive::BUTTONS_MAX) {
            return WhatsAppInteractive::buttons($body, [...array_map(fn (CarbonImmutable $s) => ['id' => $ids($s), 'title' => self::short($s, $tz)], $starts),
                ...($more !== null ? [['id' => $more, 'title' => __('Ver otros días')]] : [])]);
        }
        $starts = $more !== null ? array_slice($starts, 0, self::PER_OFFER) : $starts;
        $sections = [];
        foreach ($starts as $s) {
            $local = PublicBooking::es($s->setTimezone($tz));
            $key = $local->toDateString();
            $sections[$key] ??= ['title' => $local->isoFormat('dddd D [de] MMM'), 'rows' => []];
            $sections[$key]['rows'][] = ['id' => $ids($s), 'title' => self::time($s, $tz), 'description' => $service->name.' · '.$about];
        }

        if ($more !== null) {
            $sections[] = ['title' => __('Otros días'), 'rows' => [['id' => $more, 'title' => __('Ver otros días'), 'description' => __('Te muestro los horarios que siguen')]]];
        }

        return WhatsAppInteractive::list($body, __('Ver horarios'), array_values($sections));
    }

    /** El texto de los horarios (§5.1): qué es, cuánto dura y, si se paga antes, cuánto cuesta y cuándo llega el enlace. Con `$only` (la única hora), pregunta por esa. */
    public static function intro(BookingService $service, BookingDecision $decision, ?BookingHold $paid = null, ?string $only = null): string
    {
        // Pagó un anticipo y se quedó sin hora (0.82.0): sirve para la que elija, pero todavía queda una parte.
        if ($paid !== null && (float) $paid->balance() > 0) {
            $vars = ['service' => $service->name, 'amount' => self::money($paid->price, $paid->currency), 'when' => (string) $only];

            return $only !== null ? __('Ya pagaste :amount para reservar :service: no tienes que pagarlos otra vez. Tengo libre el :when. ¿Te la agendo?', $vars)
                : __('Ya pagaste :amount para reservar :service: no tienes que pagarlos otra vez. Elige tu nueva hora:', $vars);
        }
        $deposit = (float) $decision->balance() > 0; // las dos cifras: lo que vale y con cuánto se reserva (0.82.0)
        $amount = self::money($decision->amount, $decision->currency);
        $vars = ['service' => $service->name, 'min' => $service->duration_min, 'amount' => $deposit ? $amount : $service->withTax($amount), 'when' => (string) $only,
            'total' => $service->withTax(self::money($decision->total ?? $decision->amount, $decision->currency))];

        return match (true) {
            $only !== null && $paid !== null => __('Tu pago de :service ya está hecho: no tienes que pagar otra vez. Tengo libre el :when. ¿Te la agendo?', $vars),
            $only !== null && $deposit => __('Tengo libre el :when para :service (:min min, :total). Se reserva con :amount: si te sirve, te mando el enlace.', $vars),
            $only !== null && $decision->payment === 'before' => __('Tengo libre el :when para :service (:min min, :amount). Se paga antes: si te sirve, te mando el enlace.', $vars),
            $only !== null => __('Tengo libre el :when para :service (:min min). ¿Te la agendo?', $vars),
            $paid !== null => __('Tu pago de :service ya está hecho: no tienes que pagar otra vez. Elige tu nueva hora:', $vars),
            $deposit => __('Estos son los horarios libres para :service (:min min, :total). Se reserva con :amount: al elegir te mando el enlace.', $vars),
            $decision->payment === 'before' => __('Estos son los horarios libres para :service (:min min, :amount). Se paga antes: al elegir te mando el enlace.', $vars),
            default => __('Estos son los horarios libres para :service (:min min). Elige el que te sirva:', $vars),
        };
    }

    /** «60 min · $80.000, se paga antes» o, si usa un paquete (0.83.0), «60 min · Con tu paquete». */
    private static function about(BookingService $service, BookingDecision $decision): string
    {
        return __(':min min', ['min' => $service->duration_min]).match ($decision->payment) {
            'before' => ' · '.self::cost($service, $decision),
            'package' => ' · '.__('Con tu paquete'),
            default => '',
        };
    }

    /** Lo que cuesta algo que se paga antes: «$80.000, se paga antes» o, con un anticipo (0.82.0), «$80.000, reservas con $24.000». */
    public static function cost(BookingService $service, BookingDecision $decision): string
    {
        return (float) $decision->balance() > 0
            ? __(':total, reservas con :deposit', ['total' => $service->withTax(self::money($decision->total, $decision->currency)), 'deposit' => self::money($decision->amount, $decision->currency)])
            : __(':amount, se paga antes', ['amount' => $service->withTax(self::money($decision->amount, $decision->currency))]);
    }

    /**
     * Los horarios para el modelo: lo que verá el cliente (sin IDs).
     *
     * @param  list<CarbonImmutable>  $starts
     * @return list<array{day: string, time: string, date: string}>
     */
    public static function labels(Workspace $workspace, array $starts): array
    {
        $tz = self::timezone($workspace);

        return array_map(function (CarbonImmutable $s) use ($tz): array {
            $local = PublicBooking::es($s->setTimezone($tz));

            return ['day' => $local->isoFormat('dddd D [de] MMMM'), 'time' => self::time($s, $tz), 'date' => $local->toDateString()];
        }, $starts);
    }

    /** «sábado 22 de noviembre a las 9:00 am», en la zona del negocio. */
    public static function when(Workspace $workspace, CarbonImmutable $start): string
    {
        $tz = self::timezone($workspace);
        $local = PublicBooking::es($start->setTimezone($tz));

        return __(':day a las :time', ['day' => $local->isoFormat('dddd D [de] MMMM'), 'time' => self::time($start, $tz)]);
    }

    /**
     * Los datos de una cita para el chat: qué, cuándo, dónde, por dónde se entra y cómo se cambia. Con Meet o Teams (o el
     * enlace fijo del servicio) lleva el enlace para entrar (0.79.0). Si se reservó con un anticipo, también cuánto queda y dónde
     * se paga (0.82.0); si usa un paquete, cuántas sesiones le quedan (0.83.0).
     */
    public static function details(Workspace $workspace, BookingService $service, Appointment $appointment): string
    {
        $vars = AppointmentNotifier::vars($workspace, $appointment, $service);
        $detail = MeetingLinks::detail($appointment, $service);
        $package = $appointment->payment_status === 'package' ? PackageReturn::purchase($appointment) : null;
        $join = $service->location === 'online' && $detail !== null && preg_match('#^https?://#i', $detail) === 1 ? $detail : null;
        $line = __(':service, el :when (:place).', [
            'service' => $service->name,
            'when' => self::when($workspace, CarbonImmutable::instance($appointment->starts_at)),
            'place' => $vars['lugar'].($detail !== null && $join === null ? ': '.$detail : ''),
        ]);

        return $line.($join !== null ? ' '.__('Entra por aquí: :url', ['url' => $join]) : '')
            .' '.__('Si necesitas cambiarla o cancelarla, escríbenos por aquí o entra a :url', ['url' => $vars['enlace']])
            .((float) $appointment->balance_due > 0 ? "\n".__('Quedan :left por pagar. Puedes pagarlos en ese mismo enlace o el día de la cita.', ['left' => self::money($appointment->balance_due, $appointment->currency)]) : '')
            .($package !== null ? "\n".__('Usa una sesión de tu paquete.').' '.PackageTexts::left($package) : '');
    }

    /** Una opción del formulario de agendar (0.52.0, hasta 30): «mié 17 dic · 10:00 am». */
    public static function title(Workspace $workspace, CarbonImmutable $start): string
    {
        $tz = self::timezone($workspace);
        $local = PublicBooking::es($start->setTimezone($tz));

        return rtrim($local->isoFormat('ddd'), '.').' '.$local->format('j').' '.rtrim($local->isoFormat('MMM'), '.').' · '.self::time($start, $tz);
    }

    public static function timezone(Workspace $workspace): string
    {
        return $workspace->timezone ?: 'America/Bogota';
    }

    private static function time(CarbonImmutable $start, string $tz): string
    {
        return PublicBooking::time($start, $tz);
    }

    /** Título corto para un botón (máximo 20): «sáb 22 · 9:00 am». */
    private static function short(CarbonImmutable $start, string $tz): string
    {
        $local = PublicBooking::es($start->setTimezone($tz));

        return rtrim($local->isoFormat('ddd'), '.').' '.$local->format('j').' · '.self::time($start, $tz);
    }

    private static function inPart(CarbonImmutable $local, string $part): bool
    {
        $hour = (int) $local->format('G');

        return match ($part) {
            'morning' => $hour < 12,
            'afternoon' => $hour >= 12 && $hour < 18,
            'evening' => $hour >= 18,
            default => true,
        };
    }
}
