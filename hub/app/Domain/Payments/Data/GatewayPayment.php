<?php

declare(strict_types=1);

namespace App\Domain\Payments\Data;

use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * Un pago tal como lo devuelve la pasarela al consultarlo con la llave del negocio (0.51.0). `status` ya normalizado:
 * `approved` (pagado), `pending` (en proceso: PSE, efectivo…), `rejected` (rechazado o cancelado antes de pagarse),
 * `reversed` (estaba pagado y se devolvió: reembolso o contracargo de Mercado Pago, anulación de Wompi) u `other`.
 * `providerStatus` es el estado tal cual lo dice la pasarela (`refunded`, `charged_back`, `VOIDED`…), para la auditoría.
 * El enlace que paga sale de `reference` (Mercado Pago: `external_reference`, el id público del enlace del hub) o de
 * `linkExternalId` (Wompi: el id del enlace de pago en Wompi). `refunded` es lo que se devolvió de un pago que sigue aprobado (0.84.0:
 * devolver una parte en Mercado Pago no cambia su estado).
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
        public string $refunded = '0.00',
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

    /** Sigue aprobado, pero la pasarela ya devolvió una parte (0.84.0). */
    public function partlyRefunded(): bool
    {
        return $this->approved() && (float) $this->refunded > 0;
    }

    /** Lo que sigue cobrado de ese pago. */
    public function left(): string
    {
        $left = $this->approved() ? Decimal::sub(Decimal::of($this->amount), Decimal::of($this->refunded)) : '0.00';

        return (float) $left > 0 ? $left : '0.00';
    }
}
