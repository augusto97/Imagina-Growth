<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use RuntimeException;

/**
 * No se pudo pedir o hacer algo con un pedido desde el chat (0.48.0). `reason` es la clave para la SPA y el agente
 * (`site_off`, `plugin_old`, `status`, `paid`, `not_cod`, `open`, `window`, `no_chat`, `address`, `not_found`,
 * `site_error`) y el mensaje ya va en palabras.
 */
final class OrderActionRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
