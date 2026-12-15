<?php

declare(strict_types=1);

namespace App\Domain\Payments\Data;

use Carbon\CarbonImmutable;

/**
 * Un pago tal como lo devuelve la pasarela al consultarlo con la llave del negocio (0.51.0). `status` ya normalizado:
 * `approved` (pagado), `pending` (en proceso: PSE, efectivo…), `rejected` (rechazado, anulado o devuelto) u `other`.
 * El enlace que paga sale de `reference` (Mercado Pago: `external_reference`, el id público del enlace del hub) o de
 * `linkExternalId` (Wompi: el id del enlace de pago en Wompi).
 */
final readonly class GatewayPayment
{
    public function __construct(
        public string $id,
        public string $status,
        public string $amount,
        public string $currency,
        public ?string $method = null,
        public ?CarbonImmutable $paidAt = null,
        public ?string $reference = null,
        public ?string $linkExternalId = null,
    ) {}

    public function approved(): bool
    {
        return $this->status === 'approved';
    }
}
