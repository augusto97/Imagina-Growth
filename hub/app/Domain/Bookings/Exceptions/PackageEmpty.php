<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Exceptions;

use RuntimeException;

/** Ese paquete ya no tiene sesiones (0.83.0): alguien usó la última mientras tanto, venció o se devolvió. No se descontó nada. */
final class PackageEmpty extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('Ya usaste todas tus sesiones.'));
    }
}
