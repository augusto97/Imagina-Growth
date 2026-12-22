<?php

declare(strict_types=1);

namespace App\Domain\Surveys\Jobs;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Surveys\Actions\ScheduleSurveyRequests;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Programa las encuestas NPS y CSAT de una cita cumplida o de un lead ganado (M15, 0.78.0). */
final class ScheduleServiceSurveys implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * @param  'appointment'|'lead_won'  $trigger
     * @param  string  $subjectId  ap_… o ld_…
     */
    public function __construct(public string $workspaceIdValue, public string $trigger, public string $subjectId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ScheduleSurveyRequests $surveys): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $subject = $this->trigger === 'appointment' ? Appointment::findByPublicId($this->subjectId) : Lead::findByPublicId($this->subjectId);
        if ($workspace !== null && $subject !== null) {
            $surveys->forService($workspace, $subject);
        }
    }
}
