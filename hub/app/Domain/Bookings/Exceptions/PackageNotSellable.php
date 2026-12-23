<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Exceptions;

use InvalidArgumentException;

/** No se puede vender ese paquete ahora (0.83.0): el mensaje dice por qué, para el equipo. */
final class PackageNotSellable extends InvalidArgumentException
{
    /** @param 'paused'|'services'|'account'|'currency'|'processing' $reason */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
