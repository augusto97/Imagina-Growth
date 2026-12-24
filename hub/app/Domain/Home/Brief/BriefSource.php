<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

use App\Domain\Workspaces\Models\Workspace;

/**
 * De dónde salen los puntos de «Para hoy» (0.89.0). Cada módulo pone su fuente en un archivo propio y la registra en su
 * `ModuleServiceProvider` con `$this->app->tag([MiFuente::class], BriefSource::TAG)`. Corre dentro del espacio de trabajo, en pocas
 * consultas (el Inicio la pide en cada carga) y sin llamar a la IA ni a otros servicios.
 */
interface BriefSource
{
    public const TAG = 'igr.brief';

    /** `setup`, `money`, `cases` (0.91.0), `flows`, `agent`, `insights` o `strategy`. */
    public function group(): string;

    /** @return list<BriefPoint> */
    public function points(Workspace $workspace, BriefContext $context): array;
}
