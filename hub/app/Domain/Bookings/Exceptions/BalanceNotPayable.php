<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Exceptions;

use InvalidArgumentException;

/** No se puede cobrar lo que falta de esa cita (0.82.0): no debe nada, ya no va o hay un pago en camino. */
final class BalanceNotPayable extends InvalidArgumentException
{
    /** @param 'nothing'|'processing' $reason */
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function nothing(): self
    {
        return new self('nothing', __('Esta cita no tiene nada por cobrar.'));
    }

    public static function processing(): self
    {
        return new self('processing', __('Hay un pago en proceso: espera a que el banco lo confirme.'));
    }
}
