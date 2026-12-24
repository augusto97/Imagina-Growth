<?php

declare(strict_types=1);

namespace App\Domain\Flows\Jobs;

use App\Domain\Flows\Actions\ActivateWaitingFlows;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\ReviewSuggestions;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Revisa los flujos que esperan a Meta en un espacio de trabajo (0.28.0, revisión M1) y las mejoras que esperan lo mismo
 * (0.89.0). Se encola cuando cambia el estado de una plantilla de WhatsApp (webhook de Meta o sincronización), con unos
 * segundos de espera para juntar los cambios de una sincronización, y es único por espacio de trabajo hasta que corre.
 */
final class ActivateWaitingFlowsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('flows');
    }

    /** Encola la revisión solo si algo está esperando en ese espacio de trabajo. */
    public static function dispatchIfWaiting(string $workspaceId): void
    {
        if (DB::table('flows')->where('workspace_id', $workspaceId)->where('status', 'draft')->whereNotNull('waiting_since')->exists()
            || DB::table('flow_suggestions')->where('workspace_id', $workspaceId)->where('status', FlowSuggestion::WAITING)->exists()) {
            self::dispatch($workspaceId)->delay(now()->addSeconds(5));
        }
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue;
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

    public function handle(ActivateWaitingFlows $action, ReviewSuggestions $suggestions): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            $action->handle($workspace);
            $suggestions->finishWaiting($workspace);
        }
    }
}
