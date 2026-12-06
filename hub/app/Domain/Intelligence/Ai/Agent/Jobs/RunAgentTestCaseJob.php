<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\RunAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Support\AgentTests;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

/**
 * Un caso de una corrida de pruebas (0.18.0, cola `ai`): lo corre contra lo que pide la corrida (en `compare`, primero lo
 * publicado y luego el borrador), deja el último resultado en el caso y pone al día la corrida. Solo lleva IDs. Si el
 * trabajo falla, el caso queda como `error` para que la corrida termine igual.
 */
final class RunAgentTestCaseJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public string $workspaceIdValue, public string $runId, public string $caseId)
    {
        $this->onQueue('ai');
        $this->afterCommit();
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

    public function handle(RunAgentTestCase $action): void
    {
        $run = AgentTestRun::query()->find($this->runId);
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($run === null || $workspace === null || $run->finished()) {
            return;
        }
        $case = AgentTestCase::query()->find($this->caseId);
        if ($case === null) {
            $this->markMissing($run, 'case_deleted');

            return;
        }
        if ($run->status === 'queued') {
            $run->forceFill(['status' => 'running', 'started_at' => Carbon::now()])->save();
        }
        $primary = null;
        foreach ($run->targets() as $target) {
            $done = AgentTestResult::query()->where('run_id', $run->id)->where('case_id', $case->id)->where('target', $target)->first();
            $result = $done ?? $action->handle($workspace, $run, $case, $target);
            if ($target === AgentTests::primaryTarget($run)) {
                $primary = $result;
            }
        }
        if ($primary !== null) {
            $case->forceFill(['last_result' => $primary->status, 'last_run_at' => Carbon::now()])->save();
        }
        AgentTests::refresh($run->id);
    }

    public function failed(): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        app(CurrentWorkspace::class)->run($workspace, function (): void {
            $run = AgentTestRun::query()->find($this->runId);
            if ($run !== null && ! $run->finished()) {
                $this->markMissing($run, 'job_failed');
            }
        });
    }

    private function markMissing(AgentTestRun $run, string $error): void
    {
        foreach ($run->targets() as $target) {
            AgentTestResult::query()->firstOrCreate(['run_id' => $run->id, 'case_id' => $this->caseId, 'target' => $target],
                ['workspace_id' => $run->workspace_id, 'status' => 'error', 'error' => $error, 'transcript' => [], 'verdicts' => [], 'checks' => []]);
        }
        AgentTests::refresh($run->id);
    }
}
