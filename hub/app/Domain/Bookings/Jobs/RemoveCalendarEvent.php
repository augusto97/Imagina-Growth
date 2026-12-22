<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Jobs;

use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Models\BookingStaff;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Quita del calendario de quien atiende el evento de una cita que ya no existe (0.78.0): al borrar los datos de una persona
 * su cita se borra, y sin esto el espacio seguía ocupado con su nombre. Solo lleva el ID del evento, nada de la persona.
 */
final class RemoveCalendarEvent implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 600, 3600, 21600];

    public function __construct(public string $workspaceIdValue, public string $staffId, public string $eventId)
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
        $staff = BookingStaff::query()->find($this->staffId);
        if ($staff !== null) {
            $calendars->driver($staff)?->delete($staff, $this->eventId);
        }
    }
}
