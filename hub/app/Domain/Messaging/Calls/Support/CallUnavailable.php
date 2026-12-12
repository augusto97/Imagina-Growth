<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use RuntimeException;

/**
 * No se puede contestar, rechazar o colgar esa llamada (0.35.0): `reason` = `taken` (otra persona la contestó),
 * `ended` (ya terminó), `not_yours` (la contestó otra persona) o `meta` (Meta no aceptó; el mensaje es para la persona).
 */
final class CallUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
