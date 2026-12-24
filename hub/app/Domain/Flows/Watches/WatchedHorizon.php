<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Un momento de los que «faltan» y que no se cuenta en horas corridas (0.93.0): un plazo en días hábiles, o un aviso que tiene que salir en
 * horario legal con cierta anticipación. Los demás miran hasta la hora de ahora más su tiempo (`WatchList`).
 */
interface WatchedHorizon extends WatchedMoment
{
    /** Hasta qué fecha, incluida, ya le toca a esa hora. Nunca retrocede: una hora más tarde mira hasta lo mismo o más lejos. */
    public function horizon(Workspace $workspace, int $seconds, CarbonImmutable $at): CarbonImmutable;
}
