<?php

declare(strict_types=1);

namespace App\Domain\Payments\Exceptions;

use RuntimeException;

/**
 * Una pasarela rechazó o no respondió (0.51.0). El mensaje se puede mostrar al equipo; `reason` es la clave corta
 * (`invalid_keys`, `unreachable`, `rejected`, `amount`, `currency`, `lookup_failed`) para la API y las pruebas.
 * `lookup_failed`: la pasarela firmó el aviso (es de verdad) pero el pago no se pudo consultar con la llave del negocio.
 * `field`: el campo del formulario de conexión donde va el error, si no es el de siempre (p. ej. `private_key`).
 */
final class PaymentGatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'rejected', public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
