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

/** Borra del calendario de una persona el evento de una cita que ahora atiende otra (0.78.0). */
final class DeleteCalendarEvent implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Los invitados reciben la cancelación de este evento (0.80.0): quien la recibe crea el suyo y los invita. */
    public bool $tell = false;

    public function __construct(public string $workspaceIdValue, public string $staffId, public string $eventId, bool $tell = false)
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

    public function handle(StaffCalendar $calendars): void
    {
        $staff = BookingStaff::query()->find($this->staffId);
        $driver = $staff !== null && $staff->calendarStatus() !== 'reconnect' ? $calendars->driver($staff) : null;
        if ($staff !== null && $driver !== null) {
            $driver->delete($staff, $this->eventId, $this->tell);
        }
    }
}
