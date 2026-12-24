<?php

declare(strict_types=1);

namespace App\Domain\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un enlace de pago quedó pagado (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.2). Es para `SettlePaymentLink`,
 * después de guardar y una sola vez por enlace. Con `bookingId`, el pago es de una hora apartada: la agenda la confirma y
 * manda el único mensaje. Con `balanceFor` (0.82.0), es el saldo de una cita: la agenda lo descuenta (`ApplyBalancePayment`). Con
 * `packageFor` (0.83.0), es un paquete de sesiones: la compra queda activa (`ApplyPackagePayment`). Con `quoteFor` (0.92.0), es de una
 * cotización: si no la habían aceptado, queda aceptada (`AcceptPaidQuote`).
 */
final class PaymentLinkSettled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  string  $linkId  ULID de `payment_links`
     * @param  string|null  $bookingId  ULID del apartado (el mismo de la cita); null: no es de una cita
     * @param  string|null  $balanceFor  ULID de la cita cuyo saldo pagó; null: no es un saldo, o quien lo registró ya lo descuenta
     * @param  string|null  $packageFor  ULID de la compra del paquete que pagó; null: no es un paquete, o quien lo registró ya lo activó
     * @param  string|null  $quoteFor  ULID de la cotización que pagó, con pasarela o anotado a mano; null: no es de una
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $linkId,
        public readonly ?string $bookingId = null,
        public readonly ?string $balanceFor = null,
        public readonly ?string $packageFor = null,
        public readonly ?string $quoteFor = null,
    ) {}
}
