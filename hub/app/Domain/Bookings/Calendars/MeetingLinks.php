<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;

/**
 * **La** regla de las reuniones en línea de la agenda (0.60.0): un servicio en línea puede pedir Google Meet o Microsoft
 * Teams (`booking_services.meeting_provider`) y cada cita guarda su enlace (`appointments.meeting_url`, cifrado). La
 * reunión la crea el calendario de quien atiende: Meet con Google Calendar, Teams con el de Microsoft 365.
 */
final class MeetingLinks
{
    /** Qué calendario crea cada tipo de reunión. */
    public const CALENDAR = ['google_meet' => 'google', 'teams' => 'microsoft'];

    /**
     * Por qué la cita de esa persona no tendría su reunión, o null si se puede crear (o el servicio no la pide):
     * `no_staff` (la cita no tiene quien atiende), `no_calendar` (la persona no conectó un calendario o su app no está
     * configurada), `other_calendar` (Meet con Outlook o Teams con Google), `reconnect` (su calendario dejó de aceptar el
     * acceso, 0.77.0) o `teams_unavailable` (su cuenta de Microsoft no tiene Teams).
     */
    public static function blocker(BookingService $service, ?BookingStaff $staff): ?string
    {
        $meeting = $service->meetingProvider();
        if ($meeting === null) {
            return null;
        }
        if ($staff === null) {
            return 'no_staff';
        }
        $provider = $staff->calendarProvider();
        if ($provider === null || ! StaffCalendar::configured($provider)) {
            return 'no_calendar';
        }
        if ($provider !== self::CALENDAR[$meeting]) {
            return 'other_calendar';
        }
        if ($staff->calendarStatus() === 'reconnect') {
            return 'reconnect';
        }
        if ($meeting === 'teams' && ($staff->calendar['teams'] ?? null) === false) {
            return 'teams_unavailable';
        }

        return null;
    }

    /** Si a la cita le falta el enlace que su servicio pide y quien atiende lo puede crear ahora. */
    public static function pending(Appointment $appointment, BookingService $service, ?BookingStaff $staff): bool
    {
        $meeting = $service->meetingProvider();

        return $meeting !== null && $appointment->isActive() && self::blocker($service, $staff) === null
            && ($appointment->meeting_url === null || $appointment->meeting_provider !== $meeting);
    }

    /** El lugar en línea de la cita: el enlace de su reunión o, si no hay, el enlace fijo del servicio. */
    public static function detail(Appointment $appointment, ?BookingService $service): ?string
    {
        if ($appointment->meeting_url !== null && $appointment->meeting_url !== '') {
            return $appointment->meeting_url;
        }

        return $service?->locationDetail();
    }

    /** «Google Meet» o «Microsoft Teams» (nombres de producto, sin traducir). */
    public static function label(?string $provider): ?string
    {
        return match ($provider) {
            'google_meet' => 'Google Meet',
            'teams' => 'Microsoft Teams',
            default => null,
        };
    }
}
