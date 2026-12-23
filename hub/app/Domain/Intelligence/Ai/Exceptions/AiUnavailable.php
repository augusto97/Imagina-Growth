<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Exceptions;

use RuntimeException;

/**
 * La IA no está disponible para este pedido. `reason`: disabled (sin clave o
 * apagada), budget (tope mensual), own_budget (el tope que el
 * negocio le puso a su clave, 0.78.0), provider (error o caída del proveedor),
 * refusal (el modelo se negó), invalid (la respuesta no cumplió el esquema),
 * busy (demasiados pedidos del panel a la vez, 0.84.0: `PanelAi`).
 *
 * Con `provider`, `errorCode` dice qué contestó Anthropic (las claves de `AiProviderError::CODES`: auth, billing, model,
 * schema…) y `detail` el detalle técnico corto, sin la clave ni datos de contactos (lote 0.5.1).
 */
final class AiUnavailable extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message = '',
        ?\Throwable $previous = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message !== '' ? $message : $reason, 0, $previous);
    }

    /** Una falla que suele pasar sola en minutos (saturación, red, tiempo), no algo que alguien tenga que arreglar (0.77.0). */
    public function passing(): bool
    {
        return in_array($this->reason, ['invalid', 'busy'], true)
            || ($this->reason === 'provider' && in_array($this->errorCode, [null, 'rate_limit', 'overloaded', 'timeout', 'network', 'other'], true));
    }

    /** @return array{reason: string, code: string|null, detail: string|null} lo que se guarda del fallo */
    public function toArray(): array
    {
        return ['reason' => $this->reason, 'code' => $this->errorCode, 'detail' => $this->detail];
    }
}
