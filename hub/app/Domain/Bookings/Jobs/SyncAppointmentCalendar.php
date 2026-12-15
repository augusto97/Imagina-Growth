<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Jobs;

use App\Domain\Bookings\Actions\AppointmentCalendar;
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

    public function handle(AppointmentCalendar $calendar): void
    {
        $appointment = Appointment::query()->find($this->appointmentId);
        if ($appointment !== null) {
            $calendar->sync($appointment);
        }
    }
}
