<?php

declare(strict_types=1);

namespace App\Domain\Sites\Jobs;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Web\ReviewWebLine;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Mira si el código sigue puesto en una web (0.95.0, `ReviewWebLine`). Lo manda `igr:sites:web-line`; si no alcanza a correr, mañana le toca otra vez. */
final class ReviewWebLineJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $workspaceIdValue, public string $siteId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ReviewWebLine $review): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site !== null) {
            $review->handle($site);
        }
    }
}
