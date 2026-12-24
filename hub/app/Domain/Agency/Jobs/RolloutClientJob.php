<?php

declare(strict_types=1);

namespace App\Domain\Agency\Jobs;

use App\Domain\Agency\Rollout\RolloutEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Una mejora de la agencia en uno de sus clientes (0.94.0): un trabajo por cliente, así el que falla o tarda no frena a los demás. Lo que hace
 * falta está en su fila (`agency_rollout_clients.doing`): repetirlo no la aplica dos veces.
 */
final class RolloutClientJob implements ShouldQueue
{
    use Queueable;

    /** Las veces que puede volver a la cola mientras otra mejora entra al mismo cliente. */
    public int $tries = 40;

    public int $maxExceptions = 1;

    public int $timeout = 80; // por debajo del de `default` en Horizon (85 s)

    public function __construct(public readonly string $rolloutId, public readonly string $workspaceId)
    {
        $this->onQueue('default');
    }

    public function handle(RolloutEngine $engine): void
    {
        if (! $engine->work($this->rolloutId, $this->workspaceId)) {
            $this->release(5);
        }
    }
}
