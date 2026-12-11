<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Middleware de job: restaura el espacio de trabajo del job y su idioma (hub/CLAUDE.md §4 y §14), y deja
 * los anteriores al terminar. Con el negocio cerrado («Cerrar este negocio», 0.34.0, A14) el job no corre: se da por
 * terminado sin hacer nada (flujos, campañas, agente, informes…).
 */
final class SetWorkspaceContext
{
    public function handle(WorkspaceAware $job, Closure $next): mixed
    {
        $workspace = Workspace::query()->findOrFail($job->workspaceId());
        if (WorkspaceClosure::isClosed($workspace)) {
            Log::info('igr.jobs.workspace_closed', ['workspace' => $workspace->id, 'job' => $job::class]);

            return null;
        }

        return WorkspaceLocale::run($workspace, fn () => app(CurrentWorkspace::class)->run($workspace, fn () => $next($job)));
    }
}
