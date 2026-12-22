<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Jobs;

use App\Domain\Bookings\Calendars\EventGuests;
use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Notices\Support\NoticeLogger;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\Pii;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Invita al cliente y a quien atiende al evento que la cita ya tiene en el calendario (0.80.0). Va aparte de escribir el
 * evento: si Google o Microsoft no aceptan la invitación (un correo malo, el tope de invitados de la cuenta), la cita queda
 * igual en el calendario. Repetirlo no invita dos veces: primero mira quién está ya en el evento.
 */
final class InviteAppointmentGuests implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $workspaceIdValue, public string $appointmentId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(StaffCalendar $calendars): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $appointment = Appointment::query()->find($this->appointmentId);
        if ($workspace === null || $appointment === null || ! $appointment->isActive() || $appointment->starts_at->isPast()
            || $appointment->external_calendar_event_id === null || $appointment->calendar_invited_at !== null) {
            return;
        }
        $staff = $appointment->staff_id !== null ? BookingStaff::query()->find($appointment->staff_id) : null;
        $driver = $staff !== null && $staff->calendarStatus() === 'ok' ? $calendars->driver($staff) : null;
        $guests = $staff !== null ? EventGuests::for($workspace, $appointment, $staff) : [];
        if ($staff === null || $driver === null || $guests === []) {
            return;
        }
        $invited = $driver->invite($staff, $appointment->external_calendar_event_id, $guests);
        if ($invited) {
            // Sin tocar `updated_at`, que dice cuándo cambió la cita (`CalendarChanges`).
            Appointment::query()->whereKey($appointment->id)->toBase()->update(['calendar_invited_at' => now()]);
        }
        foreach ($guests as $guest) {
            if ($guest['who'] === 'customer') {
                NoticeLogger::record($workspace->id, 'appointment', $appointment->id, 'customer', 'invitation', 'calendar',
                    $invited ? 'sent' : 'skipped', $invited ? null : 'calendar_refused', null, Pii::maskEmail($guest['email']));
            }
        }
    }
}
