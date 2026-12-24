<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\GroupAgentFrictions;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Junta los chats en los que el agente se quedó sin respuesta por lo mismo (0.89.0, cola `ai`, `GroupAgentFrictions`). Uno a la vez por espacio
 * de trabajo. Si se corta, la noche siguiente sigue donde iba: cada turno dice si ya se miró.
 */
final class GroupFrictions implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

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

    public function handle(GroupAgentFrictions $frictions): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            $frictions->handle($workspace);
        }
    }
}
