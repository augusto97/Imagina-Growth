<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Suelta una hora apartada antes de que se acabe el tiempo (0.79.0): la persona ya no la quiere o la suelta el equipo. La
 * hora queda libre y el enlace se cierra en la pasarela. Si un pago venía en camino, no se pierde: `ConfirmPaidHold` le
 * busca hora o avisa. Repetirlo no hace nada.
 */
final class ReleaseHold
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  'client'|'team'  $reason
     *
     * @throws BookingBusy
     */
    public function handle(BookingHold $hold, string $reason, ?string $userId = null): BookingHold
    {
        return AgendaLock::hold($hold->id, function () use ($hold, $reason, $userId): BookingHold {
            // La condición va en la misma escritura: si acaba de llegar el pago, manda el pago.
            $done = BookingHold::query()->whereKey($hold->id)->where('status', 'held')->update(['status' => 'released', 'end_reason' => $reason, 'updated_at' => now()]);
            $hold->refresh();
            if ($done > 0) {
                CancelLinkAtGateway::for($hold->workspace_id, $hold->payment_link_id);
                $this->audit->handle('booking_hold.released', $hold, ['reason' => $reason], $hold->workspace_id, null, $userId);
            }

            return $hold;
        });
    }
}
