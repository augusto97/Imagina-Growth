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
        /** Cuánto se ha devuelto. Con una devolución de una parte, el pago sigue aprobado. */
        public string $refunded = '0',
        /** Por qué lo rechazó el banco (el código de la pasarela). */
        public ?string $detail = null,
        /** La suscripción de la pasarela a la que pertenece, si lo dice. */
        public ?string $subscriptionId = null,
        /** Es el cobro de una suscripción. */
        public bool $recurring = false,
    ) {}

    /** El mismo cobro con el id con el que ya estaba guardado. */
    public function withId(string $id): self
    {
        return new self($id, $this->status, $this->amount, $this->currency, $this->at, $this->paymentId, $this->method, $this->reference, $this->refunded, $this->detail, $this->subscriptionId, $this->recurring);
    }

    public function approved(): bool
    {
        return $this->status === self::APPROVED;
    }
}
