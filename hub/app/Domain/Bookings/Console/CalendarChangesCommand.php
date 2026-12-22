<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Console;

use App\Domain\Bookings\Jobs\CheckStaffCalendar;
use App\Domain\Bookings\Models\Appointment;
use Illuminate\Console\Command;

/**
 * Cada 10 minutos (0.80.0): revisa el calendario de cada persona con citas por venir copiadas en él, por si las movió o las
 * borró allá. Una consulta por persona y pasada, muy por debajo de los límites de Google y de Microsoft.
 */
final class CalendarChangesCommand extends Command
{
    protected $signature = 'igr:bookings:calendar-changes';

    protected $description = 'Revisa si las citas por venir se movieron o se borraron en el calendario de quien atiende';

    public function handle(): int
    {
        $staff = Appointment::withoutWorkspaceScope()->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())
            ->whereNotNull('external_calendar_event_id')->whereNotNull('staff_id')->distinct()->get(['workspace_id', 'staff_id']);
        foreach ($staff as $row) {
            CheckStaffCalendar::dispatch($row->workspace_id, (string) $row->staff_id);
        }
        $this->line(sprintf('%d calendarios por revisar.', $staff->count()));

        return self::SUCCESS;
    }
}
