<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences\Platforms;

/**
 * Una plataforma que saca a cada persona de la lista pasado un tiempo (Google Customer Match: a lo más 540 días,
 * 0.69.8). `SyncAudience` vuelve a subir a quien sigue en el grupo cuando su última subida tiene más de estos días.
 */
interface RefreshesMembers
{
    public function refreshDays(): int;
}
