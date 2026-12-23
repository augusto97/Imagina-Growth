<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Payments\Actions\ApplyGatewayPayment;
use App\Domain\Payments\Actions\ReportDuplicatePayment;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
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
 * Le busca hora al pago de una cita (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.2). El enlace ya quedó pagado y
 * registrado una sola vez (`SettlePaymentLink`); aquí se decide, en este orden:
 *
 * 1. Su hora sigue apartada → nace la cita.
 * 2. Venció o la soltó, pero sigue libre y no ha pasado → también. La anticipación se mide desde que la apartó.
 * 3. Tiene otra hora apartada del mismo servicio y el pago alcanza → confirma esa y el pago se muda con ella. Si dejó la
 *    primera por esa otra (`replaced`), va antes que el paso 2: es la que quiere.
 * 4. Nada sirve → `unplaced`: se le ofrecen otras horas sin volver a cobrar y se avisa al equipo.
 * 5. El apartado ya no existe (borraron a la persona) → el equipo recibe el aviso para devolverlo.
 *
 * No mira el plan ni las reglas del servicio: lo pagado se atiende. Se puede repetir las veces que haga falta (dos avisos
 * del mismo pago, un reintento, `igr:bookings:holds`): el candado del apartado y su estado dejan una sola cita.
 */
final class ConfirmPaidHold implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que todavía no tiene cita ni final. */
    public const PENDING = ['held', 'expired', 'released'];

    public int $tries = 5;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [5, 20, 60, 180];

    public function __construct(public string $workspaceIdValue, public string $linkId)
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
    public function handle(SlotFinder $slots, FinishPaidHold $finish, HoldNotifier $tell, ReportDuplicatePayment $duplicate, RecordAuditLog $audit): void
    {
        $ws = Workspace::query()->find($this->workspaceIdValue);
        $bookingId = PaymentLink::query()->whereKey($this->linkId)->value('booking_id');
        if ($ws === null || ! is_string($bookingId)) {
            return;
        }
        AgendaLock::hold($bookingId, function () use ($ws, $slots, $finish, $tell, $duplicate, $audit): void {
            $link = PaymentLink::query()->find($this->linkId);
            if ($link === null || $link->status !== 'paid') {
                return; // lo devolvieron antes de llegar aquí
            }
            $hold = BookingHold::query()->find($link->booking_id);
            if ($hold === null) {
                HoldTeamNotice::orphan($ws, $link);

                return;
            }
            if ($hold->payment_link_id !== $link->id && ! ($hold->payment_link_id === null && in_array($hold->status, self::PENDING, true))) {
                $duplicate->forBooking($link); // esa cita ya la pagó con otro enlace

                return;
            }
            if (in_array($hold->status, self::PENDING, true)) {
                $hold = $this->place($ws, $slots, $hold, $link);
                $audit->handle('booking_hold.paid', $hold, ['status' => $hold->status, 'amount' => $link->paid_amount, 'currency' => $link->currency], $ws->id);
            }
            $appointment = $hold->status === 'booked' ? Appointment::query()->find($hold->id) : null;
            if ($appointment !== null) {
                $finish->handle($ws, $hold, $appointment);
            } elseif ($hold->status === 'unplaced' && $hold->finished_at === null) {
                $tell->unplaced($ws, $hold);
                HoldTeamNotice::unplaced($ws, $hold);
                CancelLinkAtGateway::for($ws->id, $link->id);
                $hold->forceFill(['finished_at' => now()])->save();
            }
        });
    }

    /** Dónde quedó el pago: el apartado confirmado (el suyo o el otro que tenía) o el suyo sin hora. */
    private function place(Workspace $ws, SlotFinder $slots, BookingHold $hold, PaymentLink $link): BookingHold
    {
        $service = BookingService::query()->find($hold->service_id);
        $slots = $slots->askingOnce();
        if ($service !== null) {
            self::stillFree($slots, $ws, $service, $hold); // los calendarios se consultan antes del candado
        }
        $unused = null;
        $placed = AgendaLock::run($ws->id, function () use ($ws, $slots, $hold, $link, $service, &$unused): BookingHold {
            $unused = null;
            $own = BookingHold::query()->lockForUpdate()->findOrFail($hold->id);
            if (! in_array($own->status, self::PENDING, true)) {
                return $own;
            }
            $own->payment_link_id = $link->id;
            $start = CarbonImmutable::instance($own->starts_at);
            if ($service !== null && $own->isLive() && ! $slots->ignoring($own)->clashes($service, $start, $own->staff_id)) {
                PaidAppointment::create($own);

                return $own;
            }
            $other = $this->other($own, $link);
            if ($other !== null && $other->payment_link_id === null && $other->created_at?->gt(now()->subMinute()) === true) {
                throw new BookingBusy(__('Hay varias reservas a la vez. Inténtalo de nuevo.')); // le están creando su enlace en este momento
            }
            $who = $service !== null && ($other === null || $own->end_reason !== 'replaced') ? self::stillFree($slots, $ws, $service, $own) : false;
            if ($service !== null && $who !== false && ! $slots->ignoring($own)->clashes($service, $start, $who)) {
                $own->staff_id = $who;
                PaidAppointment::create($own);

                return $own;
            }
            if ($other !== null) {
                // El pago se muda: la otra hora toma este enlace y la vieja se queda sin él, para que nadie lo vuelva a usar.
                $unused = $other->payment_link_id;
                $own->forceFill(['payment_link_id' => null, 'status' => $own->status === 'held' ? 'expired' : $own->status])->save();
                $link->forceFill(['booking_id' => $other->id])->save();
                $other->payment_link_id = $link->id;
                if ($other->total !== null && (float) $link->paid_amount > (float) $other->price) {
                    // Pagó más que el anticipo de esa hora (la otra se cobraba completa): lo que ya entró no se vuelve a pedir (0.82.0).
                    $other->price = (float) $link->paid_amount < (float) $other->total ? (string) $link->paid_amount : $other->total;
                }
                PaidAppointment::create($other);

                return $other;
            }
            $own->forceFill(['status' => 'unplaced', 'finished_at' => null, 'held_until' => $own->held_until->max(now())])->save();

            return $own;
        });
        CancelLinkAtGateway::for($ws->id, $unused);

        return $placed;
    }

    /** Otra hora vigente de la misma persona y del mismo servicio que este pago cubre. */
    private function other(BookingHold $own, PaymentLink $link): ?BookingHold
    {
        return BookingHold::query()->live()->where('contact_id', $own->contact_id)->where('service_id', $own->service_id)->whereKeyNot($own->id)
            ->where('currency', $link->currency)->orderByDesc('created_at')->lockForUpdate()->get()
            ->first(fn (BookingHold $h) => (float) $link->paid_amount + (float) ApplyGatewayPayment::TOLERANCE >= (float) $h->price);
    }

    /** ¿Sigue libre su hora? Con las reglas del día en que la apartó; la que puso el equipo no depende del horario de atención. */
    private static function stillFree(SlotFinder $slots, Workspace $ws, BookingService $service, BookingHold $hold): string|null|false
    {
        $start = CarbonImmutable::instance($hold->starts_at);
        if ($start->isPast()) {
            return false;
        }
        $slots = $slots->ignoring($hold);
        if ($hold->channel === 'manual') {
            return $slots->openAt($ws, $service, $start, $hold->staff_id);
        }

        return $slots->freeAt($ws, $service, $start, $hold->staff_id, CarbonImmutable::instance($hold->created_at ?? now()));
    }
}
