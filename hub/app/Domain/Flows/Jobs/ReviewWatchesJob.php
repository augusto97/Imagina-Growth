<?php

declare(strict_types=1);

namespace App\Domain\Flows\Jobs;

use App\Domain\Flows\Watches\ReviewWatches;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/** Mira las automatizaciones «Cuando algo no pasa» de un negocio que ya les toca (0.93.0). Una a la vez por negocio. */
final class ReviewWatchesJob implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Al minuto siguiente se vuelve a mirar: no hace falta reintentar. */
    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('triggers');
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

    public function handle(ReviewWatches $review, CurrentWorkspace $current): void
    {
        $review->handle($current->get());
    }
}
