<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Holds\HoldTeamNotice;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Entró un pago del saldo de una cita, o lo devolvieron (0.82.0, docs/diseno/anticipos-citas.md §5.3): la cita vuelve a hacer su
 * cuenta (`BalanceBook`) y cierra el enlace que ya no cobra lo que falta. Con el candado de esa cita. Repetirlo no hace nada.
 *
 * Una devolución del saldo no cancela la cita: vuelve a quedar por cobrar. Si la cita ya estaba «por devolver», queda devuelta
 * cuando no falta ninguno de sus pagos; si falta alguno, el equipo recibe el aviso con cuál.
 */
final class ApplyBalancePayment implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [5, 20, 60, 180];

    /**
     * @param  string|null  $linkId  el pago que entró o se devolvió; null: solo revisar la cuenta (`igr:bookings:holds`)
     * @param  string|null  $userId  quien marcó la devolución a mano; null: lo dijo la pasarela
     */
    public function __construct(public string $workspaceIdValue, public string $appointmentId, public ?string $linkId = null, public ?string $userId = null)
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
    public function handle(BalanceBook $book): void
    {
        $ws = Workspace::query()->find($this->workspaceIdValue);
        if ($ws === null) {
            return;
        }
        AgendaLock::hold($this->appointmentId, function () use ($ws, $book): void {
            $appointment = Appointment::query()->find($this->appointmentId);
            $link = $this->linkId !== null ? PaymentLink::query()->where('balance_for', $this->appointmentId)->find($this->linkId) : null;
            if ($appointment === null) {
                if ($link?->status === 'paid') {
                    HoldTeamNotice::orphan($ws, $link); // borraron a la persona y su cita
                }

                return;
            }
            $book->update($ws, $appointment);
            if ($appointment->payment_status !== 'refund_due' || $book->finishRefund($ws, $appointment, $this->userId)) {
                return;
            }
            if ($link?->status === 'refunded' && $link->counts_in !== null && $this->userId === null) {
                HoldTeamNotice::refundLeft($ws, $appointment);
            }
        });
    }
}
