<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * No se puede contestar, rechazar, colgar o hacer esa llamada (0.35.0): `reason` = `taken` (otra persona la contestó),
 * `ended` (ya terminó), `not_yours` (la contestó otra persona) o `meta` (Meta no aceptó; el mensaje es para la persona).
 *
 * Al llamar o pedir permiso (0.36.0): `not_enabled`, `no_phone`, `no_permission`, `expired`, `denied`, `unanswered`,
 * `daily_cap`, `live`, `busy`, `policy` (lo prohíbe `SendPolicy`), `later` (ahora no: `until` dice desde cuándo),
 * `has_permission`, `request_limit` (con `until`) y `needs_template`.
 */
final class CallUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly ?CarbonImmutable $until = null)
    {
        parent::__construct($message);
    }
}
