<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Jobs;

use App\Domain\Reviews\Actions\RefreshProductReviewSummaries;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Renueva «Lo que dicen los clientes» de un espacio de trabajo (W10) en la cola `ai`, uno a la vez por espacio de
 * trabajo. Cabe en el `retry_after` de la conexión `redis` (330 s): escribe durante `BUDGET_SECONDS` y, si quedaron
 * productos sin intentar y avanzó, se vuelve a encolar para seguir.
 */
final class RefreshProductReviewSummariesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BUDGET_SECONDS = 210;

    public int $tries = 2;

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
        return [new SetWorkspaceContext, (new WithoutOverlapping('review-summaries:'.$this->workspaceIdValue))->dontRelease()->expireAfter($this->timeout + 30)];
    }

    public function handle(RefreshProductReviewSummaries $refresh): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        $out = $refresh->handle($workspace, RefreshProductReviewSummaries::MAX_PER_RUN, self::BUDGET_SECONDS);
        if ($out['pending'] > 0 && $out['written'] > 0) {
            self::dispatch($this->workspaceIdValue)->delay(now()->addSeconds(15));
        }
    }
}
