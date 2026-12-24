<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents\Jobs;

use App\Domain\Inbox\Incidents\ReviewIncidents;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Mira si muchos escriben por lo mismo en un negocio (0.93.0, `ReviewIncidents`). En la cola `ai`: no le quita tiempo a ninguna respuesta. Si
 * falla no se repite: a los cinco minutos se vuelve a mirar.
 */
final class ReviewIncidentsJob implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 300;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('ai');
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

    public function handle(ReviewIncidents $review): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            // Dos a la vez avisarían dos veces de lo mismo.
            Cache::lock(RedisKey::for($workspace->id, 'incidents:review'), $this->timeout + 10)->get(fn () => $review->handle($workspace));
        }
    }
}
