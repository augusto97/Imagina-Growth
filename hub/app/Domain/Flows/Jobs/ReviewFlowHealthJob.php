<?php

declare(strict_types=1);

namespace App\Domain\Flows\Jobs;

use App\Domain\Flows\Health\ReviewFlowHealth;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Revisa cómo está cada automatización de un negocio (0.89.0, `ReviewFlowHealth`). Va en la cola de la analítica, no en la de los flujos: recorre
 * eventos y recorridos de semanas y no puede atrasar un mensaje. Uno por negocio hasta que corre.
 */
final class ReviewFlowHealthJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 300;

    public int $uniqueFor = 900;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('analytics');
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

    public function handle(ReviewFlowHealth $review): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            $review->handle($workspace);
        }
    }
}
