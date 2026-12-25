<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Jobs;

use App\Domain\Commerce\Feed\Update\FeedGone;
use App\Domain\Commerce\Feed\Update\UpdateProductFeed;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Lee, pone en uso o actualiza un archivo de productos (0.95.0, `UpdateProductFeed`). Uno a la vez por archivo: quien lo pide lo aparta primero
 * (`product_feeds.task`, `FeedTask`). En la cola solo van los identificadores, nunca el enlace.
 */
final class ProductFeedJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const LOOK = 'look';

    public const START = 'start';

    public const REFRESH = 'refresh';

    public const REFRESH_NOW = 'refresh_now';

    /** Volver a revisar el que esperaba, con lo que contestó el dueño. */
    public const CHECK = 'check';

    /** El dueño dijo que sí a lo que llegó. */
    public const ACCEPT = 'accept';

    public const OFFERS = 'offers';

    public int $timeout = 1200;

    public int $tries = 2;

    public int $maxExceptions = 1;

    public function __construct(public string $workspaceIdValue, public string $feedId, public string $do)
    {
        $this->onQueue('analytics');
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

    public function handle(CurrentWorkspace $current, UpdateProductFeed $update): void
    {
        $feed = ProductFeed::query()->with('site')->find($this->feedId);
        $site = $feed?->site;
        if ($feed === null || $site === null || $feed->task === null) {
            return;
        }
        $workspace = $current->get();
        try {
            $done = match ($this->do) {
                self::LOOK => $update->look($feed, $site, $workspace),
                self::REFRESH => $update->refresh($feed, $site, $workspace),
                self::REFRESH_NOW => $update->refresh($feed, $site, $workspace, manual: true),
                self::START => $update->start($feed, $site, $workspace),
                self::CHECK => $update->waiting($feed, $site, $workspace),
                self::ACCEPT => $update->waiting($feed, $site, $workspace, sure: true),
                default => $update->offers($feed, $site, $workspace),
            };
        } catch (FeedGone) {
            FeedGone::clean($feed); // alguien lo quitó o lo cambió mientras se leía

            return;
        }
        if ($done === false) {
            self::dispatch($this->workspaceIdValue, $this->feedId, $this->do); // le faltan páginas: vuelve a la fila y deja pasar a los demás
        }
    }

    public function failed(?Throwable $e = null): void
    {
        $feed = ProductFeed::query()->withoutGlobalScopes()->with('site')->where('workspace_id', $this->workspaceIdValue)->whereKey($this->feedId)->first();
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($feed?->task !== null && $feed->site !== null && $workspace !== null) {
            app(CurrentWorkspace::class)->run($workspace, fn () => app(UpdateProductFeed::class)->lost($feed, $feed->site, $workspace));
        }
    }
}
