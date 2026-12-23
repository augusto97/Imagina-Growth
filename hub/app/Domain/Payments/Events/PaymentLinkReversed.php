<?php

declare(strict_types=1);

namespace App\Domain\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un pago recibido se devolvió, se anuló o tuvo un contracargo (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.2 y
 * §8.5). Es para `ReversePaymentLink`, después de guardar y una sola vez por enlace.
 */
final class PaymentLinkReversed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  string  $linkId  ULID de `payment_links`
     * @param  string|null  $userId  quien lo marcó devuelto a mano; null: lo dijo la pasarela
     * @param  string|null  $bookingId  ULID del apartado (el mismo de la cita); null: no es de una cita
     * @param  string|null  $balanceFor  ULID de la cita cuyo saldo había pagado (0.82.0); null: no es un saldo
     * @param  string|null  $packageFor  ULID de la compra del paquete que había pagado (0.83.0); null: no es un paquete
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $linkId,
        public readonly ?string $bookingId = null,
        public readonly ?string $userId = null,
        public readonly ?string $balanceFor = null,
        public readonly ?string $packageFor = null,
    ) {}
}
