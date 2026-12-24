<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;

/**
 * Una acción que sabe si lo mismo ya se hizo para esa persona, aunque fuera en otro chat (0.90.0: anotar en una hoja). Se mira **antes** de
 * preguntarle nada a nadie: confirmar dos veces el mismo pedido para que después no pase nada confunde a quien lo hace.
 */
interface DoneOnce extends ActionRunner
{
    /** Lo que quedó la primera vez, o null si es nuevo. Puede mirar en el otro sistema si sigue ahí; nunca cambia nada en él. */
    public function done(ActionCall $call): ?ActionOutcome;
}
