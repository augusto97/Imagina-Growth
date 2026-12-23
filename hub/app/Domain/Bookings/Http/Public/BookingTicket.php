<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Lo que la confirmación y la página de la cita dicen de ella: el servicio, la fecha, quién atiende, el lugar o la reunión
 * y los botones de calendario y WhatsApp. También la confirmación de muestra de la vista previa del panel, para que la
 * vista `bookings.manage` tenga un solo dueño. Separado en la 0.79.0; corre con el espacio de trabajo activo.
 */
final class BookingTicket
{
    public function __construct(private readonly BookingPageParts $parts, private readonly SlotFinder $finder) {}

    /**
     * El precio como quedó en esta cita: con un paquete no hay nada que pagar (0.83.0) y a quien se le agendó sin costo no se le
     * muestra lo que vale el servicio.
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private static function priced(Appointment $appointment, array $card): array
    {
        return match ($appointment->payment_status) {
            'package' => ['price' => (string) __('Con tu paquete'), 'price_note' => PackageTexts::position($appointment)] + $card,
            'waived' => ['price' => null] + $card,
            default => $card,
        };
    }

    /** @return array<string, mixed> los datos de la cita para la vista `bookings.manage` */
    public function data(Workspace $workspace, Appointment $appointment, ?BookingService $service, CarbonImmutable $start, CarbonImmutable $end, string $base): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $settings = BookingSettings::for($workspace);
        $business = (string) (BusinessProfile::for($workspace)['name'] ?: $workspace->name);
        $serviceName = $service->name ?? __('Cita');
        $title = $serviceName.' · '.$business;
        $details = __('Para reprogramar o cancelar: :url', ['url' => $base]);
        $where = self::where($business, $service, $appointment);
        // El enlace de la reunión de Meet o Teams de esta cita (0.60.0) o el enlace fijo del servicio.
        $detail = MeetingLinks::detail($appointment, $service);
        $kind = $service->location ?? 'onsite';
        $meeting = $appointment->meeting_url !== null ? MeetingLinks::label($appointment->meeting_provider) : null;

        return [
            'service' => $service !== null ? self::priced($appointment, $this->parts->serviceCard($workspace, $service, $settings)) : [
                'name' => $serviceName, 'description' => null, 'duration' => null, 'price' => null,
                'location' => Str::ucfirst((string) __('booking.location.onsite')), 'location_kind' => 'onsite', 'location_detail' => null, 'color' => null,
            ],
            'day' => Str::ucfirst(PublicBooking::day($start, $tz)),
            'time' => PublicBooking::time($start, $tz),
            'endTime' => PublicBooking::time($end, $tz),
            'staffName' => $appointment->staff_id !== null ? BookingStaff::query()->find($appointment->staff_id)?->name : null,
            // Quien tiene el enlace de la cita ve el detalle completo: la dirección con mapa o el enlace de la videollamada.
            'place' => match (true) {
                $detail === null => null,
                $kind === 'online' && str_starts_with($detail, 'https://') => ['kind' => 'online', 'text' => $detail, 'url' => $detail, 'app' => $meeting],
                $kind === 'onsite' => ['kind' => 'onsite', 'text' => $detail, 'url' => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($detail)],
                default => ['kind' => $kind, 'text' => $detail, 'url' => null],
            },
            'googleUrl' => self::googleCalendarUrl($title, $start, $end, $details, $where),
            'outlookUrl' => self::outlookCalendarUrl($title, $start, $end, $details, $where),
            'whatsappUrl' => self::whatsappUrl($workspace, __('Hola, tengo una cita de :service el :day a las :time.', [
                'service' => $serviceName, 'day' => PublicBooking::day($start, $tz), 'time' => PublicBooking::time($start, $tz),
            ])),
        ];
    }

    /**
     * La confirmación de muestra para la vista previa del panel (`?vista=…&paso=confirmacion`): una cita de ejemplo
     * en el próximo horario libre, sin guardar nada y con los botones apagados.
     *
     * @return array<string, mixed>
     */
    public function sample(Workspace $workspace, BookingService $service): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $settings = BookingSettings::for($workspace);
        $next = $this->finder->slots($workspace, $service, CarbonImmutable::now($tz)->startOfDay(), 14)[0]['start'] ?? null;
        $start = $next ?? CarbonImmutable::now($tz)->addDay()->setTime(10, 0)->utc();
        $end = $start->addMinutes($service->duration_min);

        return $this->data($workspace, new Appointment(['status' => 'booked']), $service, $start, $end, '#') + [
            'ok' => 'nueva', 'sentVia' => 'whatsapp', 'settings' => $settings, 'preview' => true, 'status' => 'booked',
            'bookUrl' => null, 'changeable' => true, 'rescheduling' => false, 'newStart' => null, 'newLabel' => null, 'pickUrl' => '#',
            'base' => '#', 'icsUrl' => '#', 'redirectUrl' => self::redirect($settings['redirect_url']), 'errors' => [], 'carry' => [], 'payment' => null,
            'balance' => null, 'balancePaid' => null, 'balanceBack' => false, 'upcoming' => true,
        ];
    }

    /** «Agregar a Google Calendar» sin conectar nada: el enlace de plantilla de evento de Google. */
    public static function googleCalendarUrl(string $title, CarbonImmutable $start, CarbonImmutable $end, string $details, string $location): string
    {
        $fmt = fn (CarbonImmutable $at) => $at->utc()->format('Ymd\THis\Z');

        return 'https://calendar.google.com/calendar/render?'.http_build_query([
            'action' => 'TEMPLATE', 'text' => $title, 'dates' => $fmt($start).'/'.$fmt($end), 'details' => $details, 'location' => $location,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** «Agregar a Outlook» (Outlook.com y Microsoft 365 personal): el enlace para crear el evento. */
    public static function outlookCalendarUrl(string $title, CarbonImmutable $start, CarbonImmutable $end, string $details, string $location): string
    {
        $fmt = fn (CarbonImmutable $at) => $at->utc()->format('Y-m-d\TH:i:s\Z');

        return 'https://outlook.live.com/calendar/0/deeplink/compose?'.http_build_query([
            'path' => '/calendar/action/compose', 'rru' => 'addevent', 'subject' => $title,
            'startdt' => $fmt($start), 'enddt' => $fmt($end), 'body' => $details, 'location' => $location,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * El WhatsApp del negocio con un mensaje listo (el número conectado o el de Tu negocio), o null si no tiene.
     * Corre dentro del contexto del espacio de trabajo.
     */
    public static function whatsappUrl(Workspace $workspace, string $text): ?string
    {
        $digits = WhatsAppNumber::digits($workspace, WhatsAppNumber::account(null));

        return $digits !== null ? 'https://wa.me/'.$digits.'?text='.rawurlencode($text) : null;
    }

    /** El lugar para el calendario: el negocio y cómo es la cita, con la dirección o el enlace (de su reunión) si los hay. */
    public static function where(string $business, ?BookingService $service, ?Appointment $appointment = null): string
    {
        $detail = $appointment !== null ? MeetingLinks::detail($appointment, $service) : $service?->locationDetail();

        return $business.' ('.__('booking.location.'.($service->location ?? 'onsite')).')'.($detail !== null ? ' · '.$detail : '');
    }

    public static function redirect(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
