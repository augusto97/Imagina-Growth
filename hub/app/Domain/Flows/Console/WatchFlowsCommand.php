<?php

declare(strict_types=1);

namespace App\Domain\Flows\Console;

use App\Domain\Flows\Jobs\ReviewWatchesJob;
use App\Domain\Flows\Models\FlowWatch;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Console\Command;

/**
 * Cada minuto: los negocios con una automatización «Cuando algo no pasa» que ya toca mirar (0.93.0). Un trabajo por negocio, así uno grande
 * no atrasa a los demás; el que no tiene ninguna no cuesta nada.
 */
final class WatchFlowsCommand extends Command
{
    protected $signature = 'igr:flows:watch';

    protected $description = 'Revisa las automatizaciones que empiezan cuando algo no pasa';

    public function handle(): int
    {
        $ids = FlowWatch::withoutWorkspaceScope()->where('next_at', '<=', now())
            ->whereIn('workspace_id', Workspace::query()->select('id')->whereNull('closed_at'))->distinct()->pluck('workspace_id');
        foreach ($ids as $id) {
            ReviewWatchesJob::dispatch((string) $id);
        }

        return self::SUCCESS;
    }
}
