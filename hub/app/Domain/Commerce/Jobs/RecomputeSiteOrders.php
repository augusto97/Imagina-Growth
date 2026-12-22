<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Jobs;

use App\Domain\Commerce\Actions\RecomputePaidOrders;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Al cambiar en el panel qué cuenta como venta: rehace los pedidos ya guardados de la tienda, por tandas (0.75.0). */
final class RecomputeSiteOrders implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 2;

    /** @param  array<string, mixed>  $before  los ajustes de antes (qué se quitó) */
    public function __construct(public string $workspaceIdValue, public string $siteId, public array $before)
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

    public function handle(RecomputePaidOrders $recompute, CurrentWorkspace $current): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site !== null) {
            $recompute->handle($current->get(), $site, $this->before);
        }
    }
}
