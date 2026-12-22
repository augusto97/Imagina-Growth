<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Calendars\CalendarEvent;
use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Jobs\DeleteCalendarEvent;
use App\Domain\Bookings\Jobs\InviteAppointmentGuests;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lleva la cita al calendario de quien atiende (Google o Microsoft) y guarda el enlace de su reunión (0.60.0).
 *
 * Al agendar o mover una cita de un servicio con reunión (Meet o Teams), el evento se crea **antes** de mandar la
 * confirmación, así el aviso ya lleva el enlace; si el calendario falla o la reunión todavía no está, la cita queda
 * igual y el job lo reintenta (el aviso sale con el enlace fijo del servicio, si lo hay). Si la cuenta no deja crear
 * la reunión, no se reintenta. Sin reunión, todo va al job como antes.
 */
final class AppointmentCalendar
{
    /** Segundos que espera la invitación a que el calendario termine de crear la reunión. */
    private const MEETING_WAIT = 90;

    public function __construct(private readonly StaffCalendar $calendars) {}

    public function afterChange(string $workspaceId, Appointment $appointment, BookingService $service): void
    {
        // Ya se decidió aquí: lo que la persona había hecho en su calendario deja de preguntarse y esta hora es la que va (0.80.0).
        if ($appointment->calendar_change !== null) {
            $appointment->forceFill(['calendar_change' => null])->save();
        }
        $staff = $appointment->staff_id !== null ? BookingStaff::query()->find($appointment->staff_id) : null;
        if (MeetingLinks::pending($appointment, $service, $staff)) {
            try {
                $event = $this->sync($appointment, replaceMeeting: true, tell: true);
                if ($event === null || $event->meetingError !== CalendarEvent::PENDING) {
                    return;
                }
            } catch (Throwable $e) {
                Log::warning('igr.bookings.meeting_failed', ['appointment' => $appointment->publicId(), 'error' => class_basename($e)]);
            }
        }
        SyncAppointmentCalendar::dispatch($workspaceId, $appointment->id, tell: true)->afterCommit();
    }

    /**
     * La cita pasa a otra persona (0.78.0): su evento sale del calendario de quien la tenía. La reunión de Meet o Teams
     * nació en ese evento, así que se va con él y quien la recibe crea la suya (`afterChange`).
     */
    public function leave(string $workspaceId, Appointment $appointment, string $staffId): void
    {
        $event = $appointment->external_calendar_event_id;
        $appointment->forceFill(['external_calendar_event_id' => null, 'meeting_url' => null, 'meeting_provider' => null,
            'calendar_start_at' => null, 'calendar_change' => null])->save();
        if ($event !== null) {
            DeleteCalendarEvent::dispatch($workspaceId, $staffId, $event, tell: true)->afterCommit();
        }
    }

    /**
     * Crea, mueve o borra el evento de la cita y guarda su reunión. Lanza si el calendario falla (el job reintenta).
     * Devuelve el evento escrito, o null si no había calendario, hay que volver a conectarlo (al hacerlo se copia todo,
     * `CalendarSwitch`), la cita ya no está activa o la persona la movió en su calendario y falta decidir (0.80.0): copiarla
     * otra vez borraría lo que hizo.
     *
     * @param  bool  $replaceMeeting  si pide otra reunión cuando el enlace que hay es de otro proveedor. Solo al agendar o
     *                                reprogramar, que le mandan al cliente el enlace nuevo; en segundo plano se conserva
     *                                el que ya tiene (0.77.0).
     * @param  bool  $tell  si la cita es nueva o cambió (0.80.0): se invita al cliente y a quien atiende, y los que ya
     *                      estaban invitados se enteran. Sin él solo se copia o se actualiza el texto, sin escribirle a nadie:
     *                      al conectar un calendario, al cambiar el ajuste o al volver a copiar las de antes.
     */
    public function sync(Appointment $appointment, bool $replaceMeeting = false, bool $tell = false): ?CalendarEvent
    {
        $staff = $appointment->staff_id !== null ? BookingStaff::query()->find($appointment->staff_id) : null;
        $driver = $staff !== null ? $this->calendars->driver($staff) : null;
        if ($staff === null || $driver === null || $staff->calendarStatus() === 'reconnect') {
            return null;
        }
        if (! $appointment->isActive()) {
            if ($appointment->external_calendar_event_id !== null) {
                $driver->delete($staff, $appointment->external_calendar_event_id, $appointment->starts_at->isFuture());
                $appointment->forceFill(['external_calendar_event_id' => null, 'calendar_start_at' => null, 'calendar_change' => null, 'calendar_invited_at' => null])->save();
            }

            return null;
        }
        if ($appointment->calendar_change !== null) {
            return null;
        }
        $service = BookingService::query()->findOrFail($appointment->service_id);
        $meeting = MeetingLinks::blocker($service, $staff) === null ? $service->meetingProvider() : null;
        if (! $replaceMeeting && $appointment->meeting_url !== null) {
            $meeting = null;
        }
        $before = $appointment->external_calendar_event_id;
        $event = $driver->upsert($staff, $appointment, $service, $meeting, $tell);
        $fill = ['external_calendar_event_id' => $event->id, 'calendar_start_at' => $appointment->starts_at];
        // Un evento nuevo no trae a los invitados del anterior (se cambió de calendario o de persona, o lo borraron).
        $again = $event->id !== $before && $appointment->calendar_invited_at !== null;
        if ($again) {
            $fill['calendar_invited_at'] = null;
        }
        if ($event->meetingUrl !== null) {
            $fill += ['meeting_url' => $event->meetingUrl, 'meeting_provider' => $meeting];
        }
        $appointment->forceFill($fill)->save();
        if ($again || ($tell && $appointment->calendar_invited_at === null)) {
            // Si la reunión todavía se está creando, la invitación espera a que tenga su enlace.
            InviteAppointmentGuests::dispatch($appointment->workspace_id, $appointment->id)->afterCommit()
                ->delay($event->meetingError === CalendarEvent::PENDING ? now()->addSeconds(self::MEETING_WAIT) : null);
        }
        if ($meeting === 'teams' && $event->meetingError === CalendarEvent::NOT_ALLOWED) {
            // Su cuenta de Microsoft no tiene Teams: la agenda lo dice y no se vuelve a intentar en cada cita.
            $staff->forceFill(['calendar' => ['teams' => false] + (array) $staff->calendar])->save();
        }

        return $event;
    }
}
