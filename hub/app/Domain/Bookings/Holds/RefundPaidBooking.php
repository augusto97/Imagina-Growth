<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Devolvieron el pago de una cita (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.2 y §8.5): lo avisó la pasarela
 * (reembolso, contracargo o anulación) o lo marcó el equipo con «Ya la devolví». La cita queda `refunded`; si es futura y
 * nadie la había cancelado, se cancela sola y su hora queda libre. Un pago sin hora queda `refunded`. Repetirlo no hace nada.
 */
final class RefundPaidBooking implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 90;

    /** @var list<int> */
    public array $backoff = [5, 20, 60, 180];

    /** @param string|null $userId quien lo marcó a mano; null: lo dijo la pasarela */
    public function __construct(public string $workspaceIdValue, public string $linkId, public ?string $userId = null)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** @throws BookingBusy se reintenta */
    public function handle(ChangeAppointment $change, RecordAuditLog $audit): void
    {
        $ws = Workspace::query()->find($this->workspaceIdValue);
        $link = PaymentLink::query()->find($this->linkId);
        if ($ws === null || $link === null || $link->booking_id === null || $link->status !== 'refunded') {
            return;
        }
        $id = $link->booking_id;
        AgendaLock::hold($id, function () use ($ws, $id, $link, $change, $audit): void {
            $appointment = Appointment::query()->where('payment_link_id', $link->id)->find($id);
            if ($appointment !== null) {
                if (! in_array($appointment->payment_status, ['paid', 'refund_due'], true)) {
                    return;
                }
                $appointment->forceFill(['payment_status' => 'refunded'])->save();
                $audit->handle('appointment.refunded', $appointment, ['amount' => $appointment->price, 'currency' => $appointment->currency], $ws->id, null, $this->userId);
                if ($appointment->isActive() && CarbonImmutable::instance($appointment->starts_at)->isFuture()) {
                    $change->cancel($ws, $appointment, 'system', 'refunded');
                }

                return;
            }
            // Sin cita: el pago esperaba hora, o lo devolvieron antes de que la agenda lo confirmara.
            BookingHold::query()->whereKey($id)->where('payment_link_id', $link->id)->whereIn('status', ['held', 'unplaced'])
                ->update(['status' => 'refunded', 'finished_at' => now(), 'updated_at' => now()]);
        });
    }
}
