<?php

declare(strict_types=1);

namespace App\Domain\Flows\Jobs;

use App\Domain\Flows\Suggestions\ReviewSuggestions;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Las mejoras de las automatizaciones de un negocio (0.89.0, `ReviewSuggestions`). Va en la cola de la analítica: recorre mensajes de meses y no
 * puede atrasar un envío. Como mucho una vez por semana le pide a la IA un asunto.
 */
final class SuggestFlowChangeJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 300;

    public int $uniqueFor = 7200;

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

    public function handle(ReviewSuggestions $review): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            $review->handle($workspace);
        }
    }
}
