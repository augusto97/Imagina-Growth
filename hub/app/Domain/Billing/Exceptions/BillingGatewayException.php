<?php

declare(strict_types=1);

namespace App\Domain\Billing\Exceptions;

use RuntimeException;

/**
 * Mercado Pago o PayPal rechazó algo o no respondió al cobrar un plan (0.74.0). El mensaje se le puede mostrar a la persona;
 * `reason` es la clave corta: `not_configured`, `invalid_keys`, `unreachable`, `rejected`, `currency`.
 */
final class BillingGatewayException extends RuntimeException
{
    /** @param int|null $status lo que respondió la pasarela (HTTP), si respondió */
    public function __construct(string $message, public readonly string $reason = 'rejected', public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
