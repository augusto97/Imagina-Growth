<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Las citas futuras de una persona cuando vuelve a conectar su calendario o lo cambia por otro (0.77.0):
 * `leave` las quita del anterior y `arrive` las lleva al que quedó.
 *
 * El enlace de Meet o Teams que el cliente ya tiene no cambia. Ese enlace es del evento donde nació y ni Google ni
 * Microsoft garantizan que siga sirviendo si el evento se borra, así que esas citas se quedan también en el calendario
 * anterior y en el nuevo van con el mismo enlace.
 */
final class CalendarSwitch
{
    /** Citas que se mueven como máximo, las más próximas primero. */
    private const MAX = 300;

    public function __construct(private readonly StaffCalendar $calendars) {}

    /** Antes de guardar el acceso nuevo, mientras el del calendario anterior todavía sirve. */
    public function leave(BookingStaff $staff): void
    {
        $events = $this->future($staff)->whereNotNull('external_calendar_event_id');
        $driver = $this->calendars->driver($staff);
        if ($driver !== null && $staff->calendarStatus() === 'ok') {
            $meeting = array_search($staff->calendarProvider(), MeetingLinks::CALENDAR, true);
            $moving = (clone $events)->orderBy('starts_at')->limit(self::MAX)->get();
            $stays = fn (Appointment $a) => $a->isActive() && $a->meeting_url !== null && $a->meeting_provider === $meeting;
            // Sus invitados siguen en ese evento, que es el del enlace que ya tienen: no se les invita también al nuevo.
            Appointment::query()->whereIn('id', $moving->filter($stays)->modelKeys())->toBase()->update(['calendar_invited_at' => null]);
            $ids = $moving->reject($stays)->map(fn (Appointment $a) => (string) $a->external_calendar_event_id)->all();
            try {
                $removed = $ids === [] ? 0 : $driver->deleteMany($staff, array_values($ids));
                if ($removed < count($ids)) {
                    Log::notice('igr.bookings.calendar_left_events', ['staff' => $staff->id, 'left' => count($ids) - $removed]);
                }
            } catch (Throwable $e) {
                // El calendario anterior ya no responde: sus eventos se quedan allá y el cambio sigue.
                Log::notice('igr.bookings.calendar_leave_failed', ['staff' => $staff->id, 'error' => class_basename($e)]);
            }
        }
        $events->update(['external_calendar_event_id' => null, 'calendar_start_at' => null, 'calendar_change' => null]);
    }

    /**
     * Con el calendario ya guardado: copia las citas futuras y borra las que se cancelaron mientras no servía. Las que ya
     * tienen su evento también van: pudieron cambiar de hora entre tanto, y se actualiza ese mismo evento.
     */
    public function arrive(BookingStaff $staff): void
    {
        $ids = $this->future($staff)
            ->where(fn (Builder $q) => $q->whereIn('status', Appointment::ACTIVE)->orWhereNotNull('external_calendar_event_id'))
            ->orderBy('starts_at')->limit(self::MAX)->pluck('id');
        foreach ($ids as $id) {
            SyncAppointmentCalendar::dispatch($staff->workspace_id, (string) $id)->afterCommit();
        }
    }

    /** @return Builder<Appointment> */
    private function future(BookingStaff $staff): Builder
    {
        return Appointment::query()->where('staff_id', $staff->id)->whereIn('status', [...Appointment::ACTIVE, 'cancelled'])->where('starts_at', '>', now());
    }
}
