<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use Carbon\CarbonImmutable;

/** Un pago en la pasarela: un cobro de una suscripción o el pago suelto de una factura. */
final readonly class GatewayCharge
{
    public const APPROVED = 'approved';

    public const PENDING = 'pending';

    /** Falló y la pasarela lo volverá a intentar. */
    public const RETRYING = 'retrying';

    public const REJECTED = 'rejected';

    /** Estaba aprobado y se devolvió, o hubo un contracargo. */
    public const REVERSED = 'reversed';

    public function __construct(
        public string $id,
        public string $status,
        public string $amount,
        public string $currency,
        public ?CarbonImmutable $at = null,
        public ?string $paymentId = null,
        public ?string $method = null,
        /** Nuestra referencia: el id público de la factura o de la suscripción. */
        public ?string $reference = null,
    ) {}

    public function approved(): bool
    {
        return $this->status === self::APPROVED;
    }
}
