<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Exceptions\BalanceNotPayable;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;

/**
 * «No cobrar lo que falta» (0.82.0, docs/diseno/anticipos-citas.md §4): el negocio perdona lo que queda de una cita y se cierra su
 * enlace. Queda quién y por qué. No es una venta ni una devolución: solo deja de deberse.
 */
final class WaiveBalance
{
    public function __construct(private readonly BalanceBook $book, private readonly RecordAuditLog $audit) {}

    /**
     * @return string lo que se dejó de cobrar
     *
     * @throws BalanceNotPayable no debe nada o hay un pago en camino
     * @throws BookingBusy
     */
    public function handle(Workspace $ws, Appointment $appointment, string $reason, string $userId): string
    {
        return AgendaLock::hold($appointment->id, function () use ($ws, $appointment, $reason, $userId): string {
            if (BalanceBook::live($appointment)?->processing_at !== null) {
                throw BalanceNotPayable::processing();
            }
            $amount = '0.00';
            $done = $this->book->update($ws, $appointment, function () use ($appointment, &$amount): bool {
                $this->book->recount($appointment); // lo que acaba de entrar no se perdona
                $amount = Decimal::of($appointment->balance_due);
                $appointment->balance_waived = Decimal::add(Decimal::of($appointment->balance_waived), $amount);

                return (float) $amount > 0;
            });
            if (! $done) {
                throw BalanceNotPayable::nothing();
            }
            $this->audit->handle('appointment.balance_waived', $appointment, ['amount' => $amount, 'currency' => $appointment->currency, 'why' => mb_substr(trim($reason), 0, 255)], $ws->id, null, $userId);

            return $amount;
        });
    }
}
