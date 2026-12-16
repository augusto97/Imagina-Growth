<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Jobs;

use App\Domain\ImaginaBase\Actions\PushToBase;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Una vuelta del envío de una sincronización a Base (0.64.0, cola `default`): `PushToBase` durante 40 s como mucho. Si
 * quedó pendiente, la siguiente vuelta de `igr:base:sync` (cada minuto) sigue donde iba. Único por sincronización: el
 * minuto siguiente y «Sincronizar ahora» no apilan vueltas repetidas.
 */
final class SyncToBase implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** Respaldo del candado si el proceso muere sin soltarlo. */
    public int $uniqueFor = 180;

    public function __construct(public string $syncId, public string $workspaceIdValue)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->syncId;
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

    public function handle(PushToBase $push): void
    {
        $sync = BaseSync::query()->find($this->syncId);
        if ($sync !== null) {
            $push->handle($sync);
        }
    }
}
