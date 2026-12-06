<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

use RuntimeException;
use Throwable;

/**
 * No se pudo generar la voz (0.24.0). `reason` es lo que guarda el mensaje en `payload.voice_failed` y lo que ve la
 * bandeja: `unavailable` (apagada, sin el servicio o la voz descargándose), `timeout`, `limit` (el cupo del día) o
 * `error`. Nunca se pierde la respuesta: sale por escrito.
 */
final class SynthesisFailed extends RuntimeException
{
    public const REASONS = ['unavailable', 'timeout', 'limit', 'error'];

    public function __construct(public readonly string $reason, string $detail = '', ?Throwable $previous = null)
    {
        parent::__construct($detail !== '' ? $detail : $reason, 0, $previous);
    }
}
