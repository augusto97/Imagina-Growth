<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Las uniones de perfiles de antes de la 0.75.0 dejaron en el perfil absorbido su chat, sus leads, sus citas y otras cosas:
 * este comando las pasa al perfil que quedó, por tandas y de la más vieja a la más nueva. El programador lo corre cada hora
 * hasta terminar, así que después de actualizar nadie tiene que hacer nada; repetirlo no cambia nada. En cada vuelta también
 * recoge lo que un trabajo que ya iba en camino haya escrito en un perfil recién unido.
 */
final class RepairContactMergesCommand extends Command
{
    protected $signature = 'igr:contacts:repair-merges {--limit=2000 : Uniones por vuelta}';

    protected $description = 'Pasa al perfil que quedó lo que las uniones de antes dejaron en el absorbido';

    public function handle(MergeContacts $merge, CurrentWorkspace $current): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $pending = ContactMerge::withoutWorkspaceScope()->whereNull('data_moved_at')->whereNull('reverted_at')
            ->orderBy('created_at')->orderBy('id')->limit($limit)->get(['id', 'workspace_id']);
        $recent = ContactMerge::withoutWorkspaceScope()->where('data_moved_at', '>=', now()->subHours(3))->where('created_at', '>=', now()->subHours(3))->whereNull('reverted_at')
            ->orderBy('data_moved_at')->limit($limit)->get(['id', 'workspace_id']);
        $rows = 0;
        $failed = 0;
        foreach ($pending->concat($recent) as $row) {
            $workspace = Workspace::query()->find($row->workspace_id);
            if ($workspace === null) {
                continue;
            }
            try {
                $rows += $current->run($workspace, function () use ($merge, $row): int {
                    $model = ContactMerge::query()->find($row->id);

                    return $model === null || $model->reverted_at !== null ? 0 : $merge->repair($model, $model->data_moved_at === null);
                });
            } catch (Throwable $e) {
                // Una que falla no detiene a las demás: se reporta y se intenta en la próxima vuelta.
                report($e);
                $failed++;
            }
        }
        $this->line("Uniones reparadas: {$pending->count()}; filas que pasaron: {$rows}; con error: {$failed}");

        return self::SUCCESS;
    }
}
