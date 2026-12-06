<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\NavTools;
use Illuminate\Support\Facades\DB;

/**
 * «Fijar en el menú» (0.15.0, docs/diseno/enfoque-v3.md §3): las herramientas de Estrategias que una persona quiere ver
 * siempre en el menú de un espacio de trabajo, aunque no se usen. Es una preferencia de esa persona (no cambia lo que
 * ven los demás): va en su fila de `onboarding_user_states`, sin auditoría. Solo claves de `NavTools::KEYS`.
 */
final class SaveNavPins
{
    /**
     * @param  array<mixed>  $keys
     * @return list<string> lo que quedó fijado, en el orden del menú
     */
    public function handle(Workspace $workspace, string $userId, array $keys): array
    {
        $pins = NavTools::clean($keys);
        DB::table('onboarding_user_states')->upsert(
            [['workspace_id' => $workspace->id, 'user_id' => $userId, 'nav_pins' => $pins === [] ? null : json_encode($pins), 'created_at' => now(), 'updated_at' => now()]],
            ['workspace_id', 'user_id'],
            ['nav_pins', 'updated_at'],
        );

        return $pins;
    }
}
