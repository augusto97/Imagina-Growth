<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Console;

use App\Domain\Bookings\Actions\AppointmentNotifier;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Cada 5 minutos (M18): los recordatorios a las horas que eligió el negocio (24 h y 2 h de
 * fábrica; una vez cada uno por hora de la cita, 0.78.0) y la no asistencia automática 30
 * minutos después del final de las citas que nadie marcó como cumplidas (si el negocio la
 * tiene activa).
 */
final class BookingTickCommand extends Command
{
    /** Recién agendada o avisada, la persona no necesita un recordatorio (minutos). También en `Watches\AppointmentUnconfirmed` (0.93.0). */
    public const JUST_TOLD_MIN = 30;

    private const TASK = 'bookings.tick';

    protected $signature = 'igr:bookings:tick {--now= : Fecha y hora de referencia (pruebas)}';

    protected $description = 'Envía los recordatorios de las citas y marca las no asistencias';

    public function handle(CurrentWorkspace $current, AppointmentNotifier $notifier, ChangeAppointment $change): int
    {
        $now = ($this->option('now') !== null ? CarbonImmutable::parse((string) $this->option('now')) : CarbonImmutable::now())->utc();
        $sent = 0;
        $noShows = 0;
        $workspaceIds = Appointment::withoutWorkspaceScope()->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '<=', $now->addHours(BookingSettings::MAX_REMINDER_HOURS))->where('ends_at', '>=', $now->subDays(2))
            ->distinct()->pluck('workspace_id');
        // Una cita o un negocio con un dato dañado no deja sin recordatorio ni sin marcar a los demás (0.84.0).
        KeepGoing::each(self::TASK, $workspaceIds, function (string $workspaceId) use ($current, $now, $notifier, $change, &$sent, &$noShows): void {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                return;
            }
            $current->run($workspace, function () use ($workspace, $now, $notifier, $change, &$sent, &$noShows) {
                $settings = BookingSettings::for($workspace);
                $hours = BookingSettings::reminderHours($workspace);
                $upcoming = $hours === [] ? [] : Appointment::query()->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', $now)
                    ->where('starts_at', '<=', $now->addHours(max($hours)))->get();
                $which = fn (Appointment $a): array => ['workspace' => $workspace->id, 'appointment' => $a->id];
                KeepGoing::each(self::TASK, $upcoming, function (Appointment $appointment) use ($workspace, $hours, $now, $notifier, &$sent): void {
                    $due = self::due($appointment, $hours, $now);
                    if ($due === null) {
                        return;
                    }
                    $kind = AppointmentNotifier::REMINDER.$due;
                    $notifier->send($workspace, $appointment, $kind);
                    $appointment->forceFill(['reminders' => array_replace((array) $appointment->reminders, [$kind => $now->toIso8601String()])])->save();
                    $sent++;
                }, $which);
                if ((bool) $settings['auto_no_show']) {
                    // Una que la persona movió o borró en su calendario y nadie ha respondido (0.80.0) no se da por perdida sola.
                    $missed = Appointment::query()->whereIn('status', Appointment::ACTIVE)->whereNull('calendar_change')
                        ->where('ends_at', '<=', $now->subMinutes((int) config('igr-bookings.no_show_after_min', 30)))->get();
                    KeepGoing::each(self::TASK, $missed, function (Appointment $appointment) use ($workspace, $change, &$noShows): void {
                        $change->mark($workspace, $appointment, 'no_show', 'system');
                        $noShows++;
                    }, $which);
                }
            });
        }, fn (string $workspaceId): array => ['workspace' => $workspaceId]);
        $this->line(sprintf('%d recordatorios, %d no asistencias.', $sent, $noShows));

        return self::SUCCESS;
    }

    /**
     * Qué recordatorio le toca ahora: el de la hora elegida más cercana a la cita que ya llegó. No sale si desde entonces
     * (o poco antes) la persona ya recibió algo de la cita: la confirmación, el cambio de hora u otro recordatorio. Así
     * una cita de esta tarde no recibe el de 24 h, y si se atrasaron dos sale uno solo.
     *
     * @param  list<int>  $hours  de la más cercana a la más lejana
     */
    private static function due(Appointment $appointment, array $hours, CarbonImmutable $now): ?int
    {
        $start = CarbonImmutable::instance($appointment->starts_at);
        foreach ($hours as $h) {
            $moment = $start->subHours($h);
            if ($moment->greaterThan($now)) {
                continue;
            }
            // Un recordatorio de un día antes que se atrasó casi hasta la cita ya no sirve.
            if ($h >= 12 && $start->lessThanOrEqualTo($now->addHours(3))) {
                return null;
            }
            $told = [$appointment->created_at?->toIso8601String(), ...array_values((array) $appointment->reminders)];
            foreach (array_filter($told) as $at) {
                if (CarbonImmutable::parse((string) $at)->addMinutes(self::JUST_TOLD_MIN)->greaterThan($moment)) {
                    return null;
                }
            }

            return $h;
        }

        return null;
    }
}
