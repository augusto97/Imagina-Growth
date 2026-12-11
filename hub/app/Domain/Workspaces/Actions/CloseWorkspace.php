<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Cerrar este negocio» (0.34.0, revisión de módulos A14, modulos.md M01): el dueño escribe el nombre del negocio y
 * el espacio de trabajo queda `closed`. Nada se borra al cerrar: `purge_at` marca el borrado completo a los 60 días
 * (`PurgeClosedWorkspace`) y durante los primeros 30 el dueño descarga sus datos o lo vuelve a abrir.
 *
 * Al cerrarlo deja de funcionar todo lo que corre solo, sin tocar la configuración (volver a abrirlo lo deja igual):
 * - los sitios conectados pasan a `disconnected` (la ingesta responde `site_disconnected` y el plugin guarda los eventos;
 *   los widgets, el chat de la web y las páginas públicas dejan de salir); el estado de cada uno queda en
 *   `settings.closure.sites` para devolverlo al reabrir;
 * - `SendPolicy` niega todo envío (`workspace_closed`), `SetWorkspaceContext` salta los trabajos en cola del negocio y
 *   la API pública y el MCP responden `workspace_closed`;
 * - el panel solo le responde al dueño lo de `WorkspaceClosure::ALLOWED`.
 */
final class CloseWorkspace
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(Workspace $workspace, User $user, string $confirmName): Workspace
    {
        if (mb_strtolower(trim($confirmName)) !== mb_strtolower(trim($workspace->name))) {
            throw ValidationException::withMessages(['confirm_name' => __('Escribe el nombre del negocio tal como aparece para confirmar.')]);
        }

        return DB::transaction(function () use ($workspace, $user): Workspace {
            /** @var Workspace $locked */
            $locked = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            if (WorkspaceClosure::isClosed($locked)) {
                throw ValidationException::withMessages(['workspace' => __('Este negocio ya está cerrado.')]);
            }
            $now = now()->toImmutable();
            $sites = Site::withoutWorkspaceScope()->where('workspace_id', $locked->id)
                ->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED, Site::STATUS_PENDING])
                ->pluck('status', 'id')->all();
            if ($sites !== []) {
                Site::withoutWorkspaceScope()->whereIn('id', array_keys($sites))->update(['status' => Site::STATUS_DISCONNECTED, 'updated_at' => $now]);
            }
            $settings = $locked->settings ?? [];
            $settings['closure'] = ['sites' => $sites];
            $locked->forceFill([
                'status' => WorkspaceClosure::STATUS, 'closed_at' => $now, 'closed_by' => $user->id,
                'purge_at' => WorkspaceClosure::purgeAt($now), 'settings' => $settings,
            ])->save();

            $this->audit->handle('workspace.closed', $locked, [
                'export_until' => $now->addDays(WorkspaceClosure::EXPORT_DAYS)->toDateString(),
                'purge_at' => WorkspaceClosure::purgeAt($now)->toDateString(),
                'sites' => count($sites),
            ], $locked->id, $locked->account_id, $user->id);

            return $locked;
        });
    }
}
