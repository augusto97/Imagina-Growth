<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Jobs;

use App\Domain\Bookings\Calendars\CalendarChanges;
use App\Domain\Bookings\Models\BookingStaff;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Mira si una persona de la agenda movió o borró sus citas en su calendario (0.80.0, `CalendarChanges`). */
final class CheckStaffCalendar implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Sin reintentos: en unos minutos se vuelve a mirar. */
    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $staffId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue.':'.$this->staffId;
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

    public function handle(CalendarChanges $changes): void
    {
        $staff = BookingStaff::query()->find($this->staffId);
        if ($staff === null) {
            return;
        }
        try {
            $changes->check($staff);
        } catch (Throwable $e) {
            // El calendario no respondió o hay que volver a conectarlo (la agenda ya lo dice): la cita sigue como está.
            Log::notice('igr.bookings.calendar_check_failed', ['staff' => $staff->id, 'error' => class_basename($e)]);
        }
    }
}
