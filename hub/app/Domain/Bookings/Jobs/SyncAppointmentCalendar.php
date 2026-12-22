<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Jobs;

use App\Domain\Bookings\Actions\AppointmentCalendar;
use App\Domain\Bookings\Calendars\CalendarEvent;
use App\Domain\Bookings\Models\Appointment;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Lleva la cita al calendario de la persona (Google o Microsoft): crea, mueve o borra el evento y guarda su reunión. */
final class SyncAppointmentCalendar implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** Segundos antes de volver a pedir una reunión que el calendario todavía estaba creando. */
    private const PENDING_DELAY = 30;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** La cita es nueva o cambió: sus invitados se enteran (0.80.0, `AppointmentCalendar::sync`). */
    public bool $tell = false;

    public function __construct(public string $workspaceIdValue, public string $appointmentId, bool $tell = false)
    {
        $this->tell = $tell;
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

    public function handle(AppointmentCalendar $calendar): void
    {
        $appointment = Appointment::query()->find($this->appointmentId);
        if ($appointment === null) {
            return;
        }
        $event = $calendar->sync($appointment, tell: $this->tell);
        // La reunión todavía se está creando (Google la crea aparte): se vuelve a pedir en un rato (0.69.8).
        if ($event?->meetingError === CalendarEvent::PENDING && $this->attempts() < $this->tries) {
            $this->release(self::PENDING_DELAY);
        }
    }
}
