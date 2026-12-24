<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality;

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * «Que cada persona vea su calidad» (0.88.0, docs/diseno/equipo-en-orden.md §7), en `settings.inbox.quality.people_see`. Apagado de
 * fábrica. Lo decide quien es dueño del negocio o, si no tiene, quienes lo administran (como `WorkspaceOwners`).
 */
final class QualityRules
{
    /** Con menos chats calificados no se dice un promedio ni en qué ayudarle: uno solo pesaría demasiado. */
    public const MIN_CHATS = 5;

    public static function peopleSee(Workspace $workspace): bool
    {
        $inbox = ((array) ($workspace->settings ?? []))['inbox'] ?? null;
        $quality = is_array($inbox) ? ($inbox['quality'] ?? null) : null;

        return is_array($quality) && ($quality['people_see'] ?? false) === true;
    }

    public static function canChange(CurrentWorkspace $current): bool
    {
        return match ($current->role()) {
            WorkspaceRole::Owner => true,
            WorkspaceRole::Admin => ! DB::table('workspace_user')->where('workspace_id', $current->id())->where('role', WorkspaceRole::Owner->value)->exists(),
            default => false,
        };
    }

    public static function save(Workspace $workspace, bool $peopleSee): void
    {
        DB::transaction(function () use ($workspace, $peopleSee): void {
            $fresh = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $settings = (array) ($fresh->settings ?? []);
            $settings['inbox'] = ['quality' => ['people_see' => $peopleSee]] + (array) ($settings['inbox'] ?? []);
            $fresh->forceFill(['settings' => $settings])->save();
            $workspace->setAttribute('settings', $settings);
            $workspace->syncOriginalAttribute('settings');
        });
    }
}
