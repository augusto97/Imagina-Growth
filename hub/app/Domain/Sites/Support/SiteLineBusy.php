<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use RuntimeException;

/**
 * No se llamó a la tienda (`SiteLine`): ya atiende otras órdenes (`retryAfter` 0) o viene fallando y se le da un descanso
 * (los segundos que faltan). No es un rechazo: se puede intentar después.
 */
final class SiteLineBusy extends RuntimeException
{
    public function __construct(public readonly int $retryAfter = 0)
    {
        parent::__construct(__('La tienda está ocupada en este momento.'));
    }
}
