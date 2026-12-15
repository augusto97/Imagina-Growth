<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Sms;

use RuntimeException;

/**
 * El proveedor de SMS no aceptó los datos al conectar o al comprobar la cuenta (0.58.0): `field` es el campo del
 * formulario que hay que corregir y el mensaje va en palabras para la persona. Nunca lleva la clave ni el token.
 */
final class SmsSetupFailed extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
