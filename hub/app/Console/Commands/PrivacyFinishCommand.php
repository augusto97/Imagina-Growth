<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Privacy\Actions\LeftoverErasures;
use App\Domain\Privacy\Jobs\EraseActivity;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Termina los borrados de datos personales que no se han podido completar (0.84.0, cumplimiento.md §9). Cada hora vuelve a
 * encolar los que siguen esperando a ClickHouse y revisa una vez las solicitudes de antes de la 0.84.0 que pudieron quedar
 * a medias (`LeftoverErasures`): después de actualizar nadie tiene que hacer nada, y repetirlo no cambia nada.
 */
final class PrivacyFinishCommand extends Command
{
    protected $signature = 'igr:privacy:finish {--dry-run : Solo dice cuánto falta}';

    protected $description = 'Termina los borrados de datos personales que quedaron a medias';

    /** Un borrado recién pedido lo termina su propio trabajo. */
    private const WAIT_MINUTES = 15;

    public function handle(LeftoverErasures $leftovers, CurrentWorkspace $current): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $stuck = DataRequest::withoutWorkspaceScope()->where('status', DataRequest::ERASING)->where('updated_at', '<=', now()->subMinutes(self::WAIT_MINUTES))
            ->orderBy('updated_at')->limit(500)->get(['id', 'workspace_id']);
        foreach ($dryRun ? [] : $stuck as $request) {
            KeepGoing::run('privacy.finish', fn () => EraseActivity::dispatch($request->workspace_id, $request->id), ['workspace' => $request->workspace_id, 'request' => $request->id]);
        }

        $people = 0;
        foreach (Workspace::query()->whereIn('id', LeftoverErasures::unchecked()->distinct()->pluck('workspace_id'))->get() as $workspace) {
            if (WorkspaceClosure::isClosed($workspace)) {
                continue; // al cerrado se le borra todo
            }
            KeepGoing::run('privacy.leftovers', function () use ($leftovers, $current, $workspace, $dryRun, &$people): void {
                $people += $current->run($workspace, fn (): int => $leftovers->handle($workspace, $dryRun));
            }, ['workspace' => $workspace->id]);
        }
        $this->line("Borrados esperando a terminar: {$stuck->count()}; personas que quedaron a medias antes: {$people}");

        return self::SUCCESS;
    }
}
