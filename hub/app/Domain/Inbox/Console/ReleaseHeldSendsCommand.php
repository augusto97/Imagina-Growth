<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Console;

use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Deshacer un envío» (0.88.0, `HeldSends`): cada minuto suelta lo que ni la pantalla ni `ReleaseHeldSend` soltaron (la fila de trabajos
 * estaba caída) y lo que un proceso dejó a medias al caerse, y borra los que ya cumplieron. Cada uno se toma con un `UPDATE` condicionado:
 * correrlo dos veces, o a la vez en dos servidores, no manda nada dos veces.
 */
final class ReleaseHeldSendsCommand extends Command
{
    /** Los segundos que se les dejan a la pantalla y al trabajo antes de hacerlo aquí. */
    private const LATE_SECONDS = 2 * HeldSends::GRACE_SECONDS;

    protected $signature = 'igr:inbox:held {--limit=200}';

    protected $description = 'Envía los mensajes del chat que esperaban por si los deshacían y se quedaron en el camino';

    public function handle(CurrentWorkspace $current, HeldSends $held): int
    {
        $now = now();
        $sent = 0;
        $late = DB::table('inbox_held_sends')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'held')->where('release_at', '<=', $now->copy()->subSeconds(self::LATE_SECONDS)))
                ->orWhere(fn ($q) => $q->where('status', 'releasing')->where('locked_until', '<', $now)))
            ->orderBy('clicked_at')->limit(max(1, (int) $this->option('limit')))->get(['id', 'workspace_id']);
        foreach ($late->groupBy('workspace_id') as $workspaceId => $rows) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($rows, $held, &$sent): void {
                foreach ($rows as $row) {
                    try {
                        $sent += $held->releaseDue((string) $row->id)?->status === 'sent' ? 1 : 0;
                    } catch (Throwable $e) {
                        report($e); // sigue a la espera: el siguiente minuto lo intenta otra vez
                    }
                }
            });
        }
        $pruned = HeldSends::prune();
        $this->info(__(':sent mensajes enviados y :pruned registros borrados.', ['sent' => $sent, 'pruned' => $pruned]));

        return self::SUCCESS;
    }
}
