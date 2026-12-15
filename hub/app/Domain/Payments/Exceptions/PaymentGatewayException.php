<?php

declare(strict_types=1);

namespace App\Domain\Payments\Exceptions;

use RuntimeException;

/**
 * Una pasarela rechazó o no respondió (0.51.0). El mensaje se puede mostrar al equipo; `reason` es la clave corta
 * (`invalid_keys`, `unreachable`, `rejected`, `amount`, `currency`) para la API y las pruebas.
 */
final class PaymentGatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'rejected')
    {
        parent::__construct($message);
    }
}
