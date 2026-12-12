<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Data;

use Carbon\CarbonImmutable;

/**
 * La respuesta de una persona al permiso para llamarla (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): llega en el
 * campo `messages` del webhook de Meta como `interactive.type = call_permission_reply`.
 *
 * - `accept` con `permanent` o no (temporal, con `expiresAt`); `reject` si lo negó.
 * - `source`: `user_action` (lo tocó la persona: en «¿Te podemos llamar?» o en el perfil del negocio) o `automatic`
 *   (Meta lo dio porque la persona llamó —`contextId` es un `wacid.…`— o lo quitó por 4 llamadas sin contestar).
 * - `contextId`: el mensaje que lo pidió (`wamid.…`) o la llamada (`wacid.…`).
 */
final class CallPermissionReply
{
    public function __construct(
        public readonly string $messageId,
        public readonly CarbonImmutable $at,
        public readonly string $response,            // accept | reject
        public readonly bool $permanent = false,
        public readonly ?CarbonImmutable $expiresAt = null,
        public readonly string $source = 'user_action', // user_action | automatic
        public readonly ?string $contextId = null,
        public readonly ?string $from = null,          // solo dígitos, sin «+»
        public readonly ?string $userId = null,        // BSUID
    ) {}

    public function accepted(): bool
    {
        return $this->response === 'accept';
    }

    /** Meta lo dio porque la persona llamó. */
    public function fromCall(): bool
    {
        return $this->contextId !== null && str_starts_with($this->contextId, 'wacid.');
    }
}
