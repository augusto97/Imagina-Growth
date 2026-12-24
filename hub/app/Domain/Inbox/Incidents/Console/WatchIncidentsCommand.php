<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents\Console;

use App\Domain\Inbox\Incidents\IncidentGroups;
use App\Domain\Inbox\Incidents\IncidentWindow;
use App\Domain\Inbox\Incidents\Jobs\ReviewIncidentsJob;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * «Muchos escriben por lo mismo» (0.93.0, `ReviewIncidents`): cada cinco minutos encola una revisión en los negocios donde escribió gente
 * suficiente en la última hora y en los que tienen un problema abierto. Los demás no cuestan nada.
 */
final class WatchIncidentsCommand extends Command
{
    protected $signature = 'igr:inbox:incidents';

    protected $description = 'Mira si muchas personas están escribiendo por lo mismo';

    public function handle(): int
    {
        $open = fn () => Workspace::query()->select('id')->whereNull('closed_at');
        $busy = DB::table('conversations')->whereIn('workspace_id', $open())->where('last_inbound_at', '>', now()->subMinutes(IncidentWindow::MINUTES))
            ->groupBy('workspace_id')->havingRaw('COUNT(*) >= ?', [IncidentGroups::MIN_FAILING])->pluck('workspace_id');
        $following = DB::table('chat_incidents')->whereIn('workspace_id', $open())->whereNull('ended_at')->distinct()->pluck('workspace_id');
        $workspaces = $busy->merge($following)->unique()->values();
        KeepGoing::each('igr:inbox:incidents', $workspaces, function (mixed $id): void {
            ReviewIncidentsJob::dispatch((string) $id);
        }, fn (mixed $id): array => ['workspace' => (string) $id]);
        $this->info(__(':count negocios revisados.', ['count' => $workspaces->count()]));

        return self::SUCCESS;
    }
}
