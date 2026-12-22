<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Data;

use Carbon\CarbonImmutable;

/**
 * Cambio de estado de un mensaje que informa el proveedor: sent, delivered,
 * read, opened, failed, bounced o complained.
 */
final class StatusUpdate
{
    public function __construct(
        public readonly string $providerMessageId,
        public readonly string $status,
        public readonly CarbonImmutable $at,
        public readonly ?string $error = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $bounceType = null,  // hard | soft
        public readonly bool $isMpp = false,          // apertura automática de Apple Mail
        public readonly ?string $recipient = null,    // correo o teléfono afectado (rebotes y quejas)
        public readonly ?string $pricing = null,      // WhatsApp (0.69.9): `regular`, `free_customer_service` o `free_entry_point`
        // Un correo que el proveedor ya no le entrega a esa dirección (0.80.0): `bounce` o `complaint`, la razón de la supresión.
        // El mensaje queda fallido, no rebotado: nunca salió.
        public readonly ?string $blocked = null,
    ) {}
}
