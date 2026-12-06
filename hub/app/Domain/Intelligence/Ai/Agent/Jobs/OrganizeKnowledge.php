<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\ReviewAgentKnowledge;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * El agente revisa todo lo que sabe y propone ordenarlo (0.14.0, cola `ai`, ReviewAgentKnowledge). Uno a la vez por
 * espacio de trabajo. Al terminar, la pantalla deja de mostrar «Revisando…».
 */
final class OrganizeKnowledge implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public int $uniqueFor = 3600;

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

    public function handle(ReviewAgentKnowledge $review): void
    {
        try {
            $workspace = Workspace::query()->find($this->workspaceIdValue);
            if ($workspace !== null) {
                $review->handle($workspace);
            }
        } finally {
            Cache::forget(ReviewAgentKnowledge::runningKey($this->workspaceIdValue));
        }
    }

    public function failed(): void
    {
        Cache::forget(ReviewAgentKnowledge::runningKey($this->workspaceIdValue));
    }
}
