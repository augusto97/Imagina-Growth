<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

use App\Domain\Workspaces\Models\Workspace;

/**
 * Una fuente que solo muestra sus primeros puntos y sabe buscar otro por su clave (0.89.0): el aviso de la mañana lleva a un punto que, a
 * media tarde, puede ya no estar entre los primeros y sigue sin arreglar.
 */
interface FindsBriefPoint
{
    public function find(Workspace $workspace, BriefContext $context, string $key): ?BriefPoint;
}
