<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Jobs;

use App\Domain\Onboarding\Actions\LearnAgentSetup;
use App\Domain\Onboarding\Support\AgentSetupStatus;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** «Tu agente aprende» (0.15.0) en la cola `ai`: uno a la vez por espacio de trabajo; deja el resultado en AgentSetupStatus. */
final class LearnAgentSetupJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('ai');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(LearnAgentSetup $learn): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        try {
            $result = $learn->handle($workspace);
        } catch (Throwable $e) {
            report($e);
            $result = ['status' => 'failed', 'reason' => 'provider'];
        }
        AgentSetupStatus::put($workspace->id, $result + ['finished_at' => now()->toIso8601String()]);
    }

    public function failed(?Throwable $e): void
    {
        AgentSetupStatus::put($this->workspaceIdValue, ['status' => 'failed', 'reason' => 'provider', 'finished_at' => now()->toIso8601String()]);
    }
}
