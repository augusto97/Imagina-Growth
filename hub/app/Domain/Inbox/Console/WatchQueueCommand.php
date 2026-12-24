<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Console;

use App\Domain\Inbox\Actions\WatchQueue;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * «Avísame» (0.88.0, `Actions\WatchQueue`): cada 5 minutos, y solo en los negocios donde alguien lo pidió, mira cuántos clientes
 * esperan. Sin nadie que lo haya pedido es una consulta a una tabla vacía.
 */
final class WatchQueueCommand extends Command
{
    protected $signature = 'igr:inbox:queue-watch';

    protected $description = 'Avisa a quien lo pidió cuando muchos clientes llevan rato esperando en la bandeja';

    public function handle(CurrentWorkspace $current, WatchQueue $watch): int
    {
        $told = 0;
        $workspaces = Workspace::query()->whereIn('id', DB::table('inbox_queue_watches')->distinct()->pluck('workspace_id'))->get();
        KeepGoing::each('igr:inbox:queue-watch', $workspaces, function (Workspace $workspace) use ($current, $watch, &$told): void {
            $told += $current->run($workspace, fn (): int => $watch->handle($workspace));
        }, fn (Workspace $workspace): array => ['workspace' => $workspace->id]);
        $this->info(__(':count personas avisadas de los clientes que esperan.', ['count' => $told]));

        return self::SUCCESS;
    }
}
