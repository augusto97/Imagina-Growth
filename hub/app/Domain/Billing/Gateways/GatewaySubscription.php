<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use Carbon\CarbonImmutable;

/** Cómo está una suscripción en la pasarela. */
final readonly class GatewaySubscription
{
    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    /** Pausada por la persona o por la pasarela después de varios cobros fallidos: no cobra más. */
    public const PAUSED = 'paused';

    public const ENDED = 'ended';

    public function __construct(
        public string $id,
        public string $status,
        public ?CarbonImmutable $nextChargeAt = null,
        /** El último cobro falló (PayPal lo dice aquí; Mercado Pago, en sus cobros). */
        public ?CarbonImmutable $failedAt = null,
        /** La pasarela lo va a volver a intentar. */
        public bool $retrying = false,
    ) {}
}
