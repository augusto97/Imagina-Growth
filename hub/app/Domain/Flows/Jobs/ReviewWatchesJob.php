<?php

declare(strict_types=1);

namespace App\Domain\Flows\Jobs;

use App\Domain\Flows\Watches\ReviewWatches;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Un turno de las automatizaciones «Cuando algo no pasa» de un negocio que ya les toca (0.93.0). En la fila hay uno por negocio y nunca corren
 * dos del mismo a la vez. Si no le alcanzó el turno, pide otro al final de la fila: primero pasan los demás negocios.
 */
final class ReviewWatchesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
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
        $workspace = $current->get();
        $lock = Cache::lock(RedisKey::for($workspace->id, 'flow-watches'), 90);
        if (! $lock->get()) {
            return; // el turno anterior sigue en otro proceso, y si le falta pide el siguiente
        }
        try {
            $more = $review->handle($workspace);
        } finally {
            $lock->release();
        }
        if ($more) {
            self::dispatch($workspace->id);
        }
    }
}
