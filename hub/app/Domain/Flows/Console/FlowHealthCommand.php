<?php

declare(strict_types=1);

namespace App\Domain\Flows\Console;

use App\Domain\Flows\Jobs\ReviewFlowHealthJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use Illuminate\Console\Command;

/**
 * Una vez al día, antes del aviso de la mañana: cómo está cada automatización encendida de cada negocio (0.89.0). Encola una revisión por
 * negocio, separadas unos segundos para no llenar la cola de golpe.
 */
final class FlowHealthCommand extends Command
{
    protected $signature = 'igr:flows:health';

    protected $description = 'Revisa si alguna automatización dejó de enviar';

    /** Segundos entre un negocio y el siguiente, hasta una hora para todos. */
    private const EVERY = 2;

    public function handle(): int
    {
        $ids = Flow::withoutWorkspaceScope()->where('status', Flow::ACTIVE)->distinct()->pluck('workspace_id')
            // Las que tenían alguna parada y ya no tienen ninguna encendida: se quita su aviso.
            ->merge(FlowHealthCheck::withoutWorkspaceScope()->distinct()->pluck('workspace_id'))->unique()->values();
        foreach ($ids as $i => $id) {
            ReviewFlowHealthJob::dispatch((string) $id)->delay(now()->addSeconds(($i * self::EVERY) % 3600));
        }
        $this->line("Negocios por revisar: {$ids->count()}");

        return self::SUCCESS;
    }
}
