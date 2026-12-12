<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Data;

use Carbon\CarbonImmutable;

/**
 * Un cambio del campo `calls` del webhook de Meta (llamadas de WhatsApp, 0.35.0, docs/diseno/llamadas-whatsapp.md):
 * `connect` (empieza a sonar, con la oferta SDP del cliente) o `terminate` (terminó, con su estado y, si se contestó,
 * la duración). `from` falta si la persona solo tiene nombre de usuario; `userId` (BSUID) viene siempre.
 * La oferta SDP solo vive en memoria: `ReceiveCall` la guarda cifrada en la caché unos segundos y nunca en MariaDB.
 *
 * Las que hace el negocio (0.36.0, `direction = out`): `connect` trae la **respuesta** SDP de Meta (`answerSdp`),
 * `status` los avances (`RINGING`, `ACCEPTED`, `REJECTED`) y `terminate` el final con el costo real si Meta lo manda
 * (`cost`, **[verificar]**).
 */
final class CallEvent
{
    public function __construct(
        public readonly string $providerCallId,
        public readonly string $event,               // connect | terminate | status
        public readonly CarbonImmutable $at,
        public readonly string $direction = 'in',    // in (USER_INITIATED) | out (BUSINESS_INITIATED)
        public readonly ?string $from = null,        // solo dígitos, sin «+»
        public readonly ?string $userId = null,      // BSUID
        public readonly ?string $profileName = null,
        public readonly ?string $sdp = null,         // oferta SDP de `connect`
        public readonly ?string $status = null,      // COMPLETED | FAILED (terminate); RINGING | ACCEPTED | REJECTED (status)
        public readonly ?CarbonImmutable $startedAt = null,
        public readonly ?CarbonImmutable $endedAt = null,
        public readonly ?int $duration = null,       // segundos, solo si se contestó
        public readonly ?string $errorCode = null,
        public readonly ?string $answerSdp = null,   // respuesta SDP de `connect` en una llamada del negocio
        /** @var array{minor: int, currency: string}|null */
        public readonly ?array $cost = null,
    ) {}
}
