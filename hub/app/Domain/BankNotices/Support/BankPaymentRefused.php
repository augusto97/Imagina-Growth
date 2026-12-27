<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Support;

use RuntimeException;

/**
 * No se pudo hacer con un pago que avisó el banco (0.96.0): el motivo en palabras para la persona, su clave y el código HTTP.
 */
final class BankPaymentRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
