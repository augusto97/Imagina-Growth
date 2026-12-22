<?php

declare(strict_types=1);

namespace App\Domain\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un enlace de pago quedó pagado (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.2). Es para `SettlePaymentLink`,
 * después de guardar y una sola vez por enlace. Con `bookingId`, el pago es de una hora apartada: la agenda la confirma y
 * manda el único mensaje.
 */
final class PaymentLinkSettled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  string  $linkId  ULID de `payment_links`
     * @param  string|null  $bookingId  ULID del apartado (el mismo de la cita); null: no es de una cita
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $linkId,
        public readonly ?string $bookingId = null,
    ) {}
}
