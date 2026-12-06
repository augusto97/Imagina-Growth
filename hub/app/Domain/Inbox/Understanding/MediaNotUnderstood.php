<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding;

use RuntimeException;
use Throwable;

/**
 * No se pudo entender una nota de voz, una foto o un PDF. `reason` es una de `MediaUnderstanding::REASONS` (lo que ve la
 * bandeja); `retryable` dice si vale la pena que la cola lo intente otra vez (el servicio está cargando el modelo, no
 * respondió o el proveedor falló un momento).
 */
class MediaNotUnderstood extends RuntimeException
{
    public function __construct(public readonly string $reason, string $detail = '', public readonly bool $retryable = false, ?Throwable $previous = null)
    {
        parent::__construct($detail !== '' ? $detail : $reason, 0, $previous);
    }
}
