<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality\Jobs;

use App\Domain\Inbox\Quality\ScorePeople;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Las notas de antes de la 0.88.0 de un negocio, en cuanto alguien que administra abre «Calidad»: así ve a su equipo ese mismo día sin
 * esperar a `igr:quality:people`, que lo hace de noche con todos. Sin IA (`ScorePeople`).
 */
final class NameOldScores implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    /** Mientras corre no se encola otro; si se cae, se puede volver a pedir a los diez minutos. */
    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('default');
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

    public function handle(): void
    {
        ScorePeople::old(ScorePeople::PER_RUN, $this->workspaceIdValue);
    }
}
