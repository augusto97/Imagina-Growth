<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

/** De qué habla un aviso de la pasarela. Solo el id: lo que pasó se consulta con nuestras llaves. */
final readonly class GatewayEvent
{
    public const SUBSCRIPTION = 'subscription';

    /** Un cobro de una suscripción. */
    public const CHARGE = 'charge';

    /** Un pago (Mercado Pago). */
    public const PAYMENT = 'payment';

    /** Un contracargo: el banco del cliente pidió el dinero de vuelta (Mercado Pago). */
    public const CHARGEBACK = 'chargeback';

    /** Una orden (PayPal). */
    public const ORDER = 'order';

    public function __construct(public string $kind, public string $id) {}
}
