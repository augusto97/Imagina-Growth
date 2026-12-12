<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Data;

use Carbon\CarbonImmutable;

/**
 * Un cambio del campo `calls` del webhook de Meta (llamadas de WhatsApp, 0.35.0, docs/diseno/llamadas-whatsapp.md):
 * `connect` (empieza a sonar, con la oferta SDP del cliente) o `terminate` (terminó, con su estado y, si se contestó,
 * la duración). `from` falta si la persona solo tiene nombre de usuario; `userId` (BSUID) viene siempre.
 * La oferta SDP solo vive en memoria: `ReceiveCall` la guarda cifrada en la caché unos segundos y nunca en MariaDB.
 */
final class CallEvent
{
    public function __construct(
        public readonly string $providerCallId,
        public readonly string $event,               // connect | terminate
        public readonly CarbonImmutable $at,
        public readonly string $direction = 'in',    // in (USER_INITIATED) | out (BUSINESS_INITIATED)
        public readonly ?string $from = null,        // solo dígitos, sin «+»
        public readonly ?string $userId = null,      // BSUID
        public readonly ?string $profileName = null,
        public readonly ?string $sdp = null,         // oferta SDP de `connect`
        public readonly ?string $status = null,      // COMPLETED | FAILED (terminate)
        public readonly ?CarbonImmutable $startedAt = null,
        public readonly ?CarbonImmutable $endedAt = null,
        public readonly ?int $duration = null,       // segundos, solo si se contestó
        public readonly ?string $errorCode = null,
    ) {}
}
