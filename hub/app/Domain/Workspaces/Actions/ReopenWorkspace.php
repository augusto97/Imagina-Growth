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
 * Vuelve a abrir un negocio cerrado dentro de los 30 días (`WorkspaceClosure::withinExport`): `active`, sin fechas de
 * cierre ni de borrado, y los sitios que el cierre desconectó vuelven al estado que tenían (los que alguien
 * desconectó o volvió a conectar después no se tocan). Lo demás nunca cambió.
 */
final class ReopenWorkspace
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(Workspace $workspace, User $user): Workspace
    {
        return DB::transaction(function () use ($workspace, $user): Workspace {
            /** @var Workspace $locked */
            $locked = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            if (! WorkspaceClosure::isClosed($locked)) {
                throw ValidationException::withMessages(['workspace' => __('Este negocio no está cerrado.')]);
            }
            if (! WorkspaceClosure::withinExport($locked)) {
                throw ValidationException::withMessages(['workspace' => __('Pasaron los 30 días para volver a abrir este negocio.')]);
            }
            $settings = $locked->settings ?? [];
            $sites = is_array($settings['closure']['sites'] ?? null) ? $settings['closure']['sites'] : [];
            foreach ($sites as $id => $status) {
                if (is_string($status) && in_array($status, [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED, Site::STATUS_PENDING], true)) {
                    Site::withoutWorkspaceScope()->where('workspace_id', $locked->id)->whereKey((string) $id)
                        ->where('status', Site::STATUS_DISCONNECTED)->update(['status' => $status, 'updated_at' => now()]);
                }
            }
            unset($settings['closure']);
            $closedAt = $locked->closed_at;
            $locked->forceFill(['status' => 'active', 'closed_at' => null, 'closed_by' => null, 'purge_at' => null, 'settings' => $settings])->save();

            $this->audit->handle('workspace.reopened', $locked, [
                'closed_at' => $closedAt?->toDateString(),
                'sites' => count($sites),
            ], $locked->id, $locked->account_id, $user->id);

            return $locked;
        });
    }
}
