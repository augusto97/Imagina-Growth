<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use RuntimeException;

/** Conectar no se puede (clave mala, dominio que no está en la cuenta…): 422 en ese campo con el motivo en palabras. */
final class ApiEmailSetupError extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
