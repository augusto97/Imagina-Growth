<?php

declare(strict_types=1);

namespace App\Domain\Payments\Data;

use Carbon\CarbonImmutable;

/**
 * Un pago tal como lo devuelve la pasarela al consultarlo con la llave del negocio (0.51.0). `status` ya normalizado:
 * `approved` (pagado), `pending` (en proceso: PSE, efectivo…), `rejected` (rechazado o cancelado antes de pagarse),
 * `reversed` (estaba pagado y se devolvió: reembolso o contracargo de Mercado Pago, anulación de Wompi) u `other`.
 * `providerStatus` es el estado tal cual lo dice la pasarela (`refunded`, `charged_back`, `VOIDED`…), para la auditoría.
 * El enlace que paga sale de `reference` (Mercado Pago: `external_reference`, el id público del enlace del hub) o de
 * `linkExternalId` (Wompi: el id del enlace de pago en Wompi).
 */
final readonly class GatewayPayment
{
    public const REVERSED = 'reversed';

    public function __construct(
        public string $id,
        public string $status,
        public string $amount,
        public string $currency,
        public ?string $method = null,
        public ?CarbonImmutable $paidAt = null,
        public ?string $reference = null,
        public ?string $linkExternalId = null,
        public ?string $providerStatus = null,
    ) {}

    public function approved(): bool
    {
        return $this->status === 'approved';
    }

    /** Estaba pagado y la pasarela lo devolvió (reembolso, contracargo o anulación). */
    public function reversed(): bool
    {
        return $this->status === self::REVERSED;
    }
}
