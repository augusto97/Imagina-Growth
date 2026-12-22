<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use Carbon\CarbonImmutable;

/**
 * Lo que la persona hizo en su propio calendario con las citas por venir (0.80.0): si movió o borró una, queda la pregunta
 * en la agenda (`appointments.calendar_change`) y se avisa al equipo. **Nunca cambia la cita ni le escribe al cliente**:
 * eso lo decide alguien desde la agenda.
 *
 * Se comparan tres horas: la de la cita, la que Growth escribió por última vez en el calendario (`calendar_start_at`) y la
 * que tiene ahora el evento. Si la que cambió es la cita, lo que falta es copiarla, no preguntar.
 */
final class CalendarChanges
{
    /** Citas que se miran por persona, las más próximas primero (las mismas que se copian al conectar). */
    private const MAX = 300;

    /** Minutos que se le dan a un cambio propio para llegar al calendario (el trabajo reintenta a los 60 y 300 segundos). */
    private const SETTLE_MIN = 10;

    public function __construct(private readonly StaffCalendar $calendars) {}

    /** @return int cuántas citas tienen una pregunta nueva */
    public function check(BookingStaff $staff): int
    {
        $driver = $this->calendars->driver($staff);
        $connected = $staff->calendar['connected_at'] ?? null;
        // Recién conectado, sus citas todavía se están copiando.
        if ($driver === null || $staff->calendarStatus() !== 'ok' || (is_string($connected) && CarbonImmutable::parse($connected)->addMinutes(self::SETTLE_MIN)->isFuture())) {
            return 0;
        }
        $appointments = Appointment::query()->where('staff_id', $staff->id)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())
            ->whereNotNull('external_calendar_event_id')->orderBy('starts_at')->limit(self::MAX)->get();
        if ($appointments->isEmpty()) {
            return 0;
        }
        // Las que ya tienen su pregunta van al final: los eventos que no salen en el rango se buscan uno por uno, con un tope.
        $ids = array_values($appointments->sortBy(fn (Appointment $a) => $a->calendar_change === null ? 0 : 1)->map(fn (Appointment $a) => (string) $a->external_calendar_event_id)->all());
        $events = $driver->locate($staff, $ids, CarbonImmutable::now(), CarbonImmutable::instance($appointments->max('ends_at'))->addDay());
        $new = 0;
        foreach ($appointments as $appointment) {
            if (array_key_exists((string) $appointment->external_calendar_event_id, $events)) {
                $new += $this->compare($appointment, $events[(string) $appointment->external_calendar_event_id]) ? 1 : 0;
            }
        }

        return $new;
    }

    /** @param array{0: CarbonImmutable, 1: CarbonImmutable}|null $event */
    private function compare(Appointment $appointment, ?array $event): bool
    {
        $ours = CarbonImmutable::instance($appointment->starts_at);
        $written = $appointment->calendar_start_at !== null ? CarbonImmutable::instance($appointment->calendar_start_at) : null;
        if ($event !== null && $event[0]->equalTo($ours)) {
            if ($appointment->calendar_change !== null || $written === null || ! $written->equalTo($ours)) {
                $this->store($appointment, ['calendar_change' => null, 'calendar_start_at' => $ours]);
                if ($written === null) {
                    // De antes de la 0.80.0: su evento no dice con quién es la cita. Se reescribe una vez, sin avisarle a nadie.
                    SyncAppointmentCalendar::dispatch($appointment->workspace_id, $appointment->id);
                }
            }

            return false;
        }
        $recent = $appointment->updated_at !== null && $appointment->updated_at->gt(now()->subMinutes(self::SETTLE_MIN));
        if ($written !== null ? ! $written->equalTo($ours) : $recent) {
            // La que cambió es la cita: si lleva rato sin llegar al calendario, se vuelve a copiar.
            if (! $recent) {
                SyncAppointmentCalendar::dispatch($appointment->workspace_id, $appointment->id, tell: true);
            }

            return false;
        }
        $change = ['kind' => $event === null ? 'deleted' : 'moved', 'start' => $event !== null ? $event[0]->toIso8601ZuluString() : null,
            'end' => $event !== null ? $event[1]->toIso8601ZuluString() : null];
        $before = $appointment->calendar_change;
        if ($before !== null && array_intersect_key($before, $change) == $change) {
            return false;
        }
        if (! $this->store($appointment, ['calendar_change' => json_encode($change + ['at' => now()->toIso8601ZuluString()], JSON_THROW_ON_ERROR)]) || $before !== null) {
            return false;
        }
        // Sin la hora escrita (las citas de antes de la 0.80.0) no se sabe desde cuándo no coinciden: se pregunta en la
        // agenda, sin mandar un aviso por cada una al actualizar.
        if ($written !== null) {
            NotifyAppointmentTeam::dispatch($appointment->workspace_id, $appointment->id, $event === null ? 'calendar_deleted' : 'calendar_moved');
        }

        return true;
    }

    /**
     * Solo si la cita sigue como se leyó: mientras se consultaba el calendario alguien la pudo mover o cancelar. No toca
     * `updated_at`, que dice cuándo cambió la cita.
     *
     * @param  array<string, mixed>  $values
     */
    private function store(Appointment $appointment, array $values): bool
    {
        return Appointment::query()->whereKey($appointment->id)->where('starts_at', $appointment->starts_at)->whereIn('status', Appointment::ACTIVE)
            ->where('external_calendar_event_id', $appointment->external_calendar_event_id)->toBase()->update($values) > 0;
    }
}
