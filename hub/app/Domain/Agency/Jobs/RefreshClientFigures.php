<?php

declare(strict_types=1);

namespace App\Domain\Agency\Jobs;

use App\Domain\Agency\Support\ClientFigures;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Vuelve a calcular las cifras de unos clientes del tablero de la agencia (0.84.0, P17). Va en `default` y no en `analytics`:
 * hay una persona mirando la pantalla y allá puede esperar detrás de un informe largo. Uno que falla no frena a los demás.
 */
final class RefreshClientFigures implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80; // por debajo del de `default` en Horizon (85 s)

    /** @param  list<string>  $workspaceIds */
    public function __construct(public readonly array $workspaceIds)
    {
        $this->onQueue('default');
    }

    public function handle(ClientFigures $figures): void
    {
        $workspaces = Workspace::query()->whereIn('id', $this->workspaceIds)->get()->keyBy('id');
        foreach ($this->workspaceIds as $id) {
            $workspace = $workspaces->get($id);
            if ($workspace !== null) {
                $figures->refresh($workspace);
            }
        }
    }
}
