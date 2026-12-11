<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use RuntimeException;

/**
 * «Confirmar pago» no se pudo hacer (0.32.0, C4): el motivo en palabras para la persona, su clave (`not_found`,
 * `not_payable`, `plugin_old`, `site_off`, `busy`, `site_error`) y el código HTTP que corresponde.
 */
final class ChatPaymentRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
