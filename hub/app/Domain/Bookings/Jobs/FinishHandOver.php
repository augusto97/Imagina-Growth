<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Jobs;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Lo que falta de cada cita al pasarlas todas a otra persona (0.78.0): su calendario y el aviso al cliente. */
final class FinishHandOver implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $workspaceIdValue, public string $appointmentId, public bool $notify)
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

    public function handle(ChangeAppointment $change): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $appointment = Appointment::query()->find($this->appointmentId);
        if ($workspace !== null && $appointment !== null && $appointment->isActive()) {
            $change->settle($workspace, $appointment, $this->notify);
        }
    }
}
