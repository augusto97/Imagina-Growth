<?php

declare(strict_types=1);

namespace App\Domain\Sites\Alerts;

use App\Domain\Sites\Models\Site;
use Closure;
use Illuminate\Support\Facades\DB;

/** Lo que se sabe y se avisó de cada tienda, por tema, en `sites.alerts` (0.84.0). */
final class SiteAlertState
{
    /** @param  Closure(array<string, mixed>|null): (array<string, mixed>|null)  $change  recibe lo guardado del tema; null lo borra */
    public static function change(Site $site, string $topic, Closure $change): void
    {
        DB::transaction(function () use ($site, $topic, $change): void {
            // Se lee otra vez: dos peticiones a la vez no se pisan lo de otro tema.
            $row = Site::withoutWorkspaceScope()->whereKey($site->id)->where('workspace_id', $site->workspace_id)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $all = $row->alerts ?? [];
            $value = $change(is_array($all[$topic] ?? null) ? $all[$topic] : null);
            unset($all[$topic]);
            $all = $value === null ? $all : $all + [$topic => $value];
            Site::withoutWorkspaceScope()->whereKey($row->id)->update(['alerts' => $all === [] ? null : json_encode($all)]);
            $site->setAttribute('alerts', $all === [] ? null : $all);
            $site->syncOriginalAttribute('alerts');
        });
    }
}
