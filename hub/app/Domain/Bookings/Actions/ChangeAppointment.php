<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PackageExpires;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Packages\PackageReturn;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Support\AppointmentEvents;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Cambios de una cita (M18): reprogramar (con las mismas reglas que agendar),
 * cambiar quién atiende (0.78.0), cancelar y marcar cumplida o no asistida. Cada cambio emite su evento, mueve
 * el calendario de quien atiende (`AppointmentCalendar`) y avisa a la persona cuando corresponde. Lo que ocupa otra hora
 * pasa por el mismo candado que agendar (0.79.0, `AgendaLock`). Mover una cita pagada no la cobra otra vez.
 *
 * Cancelar y marcar «no asistió» dejan en cero lo que faltaba por cobrar y cierran su enlace (0.82.0, `BalanceBook`), con la
 * fila de la cita bloqueada: un pago que entra a la vez espera, y dos personas que cancelan juntas avisan una sola vez.
 *
 * Una cita de un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §4): moverla no gasta otra sesión, pero el cliente no la puede dejar
 * para después del vencimiento; cancelarla la devuelve según `PackageReturn`, y siempre si cancela el negocio; no asistir la gasta.
 */
final class ChangeAppointment
{
    public function __construct(
        private readonly SlotFinder $slots,
        private readonly AppointmentNotifier $notifier,
        private readonly AppointmentCalendar $calendar,
        private readonly RecordAuditLog $audit,
        private readonly BalanceBook $balance,
        private readonly PackageLedger $packages,
    ) {}

    /**
     * @param  'contact'|'staff'|'system'  $by
     * @param  bool  $confirmedInChat  el cambio se confirmó en el chat: el aviso sale solo por correo
     * @param  bool  $team  desde el panel (0.78.0): sin anticipación mínima ni tope del día; con `otherTime`, tampoco horario
     * @param  string|false|null  $staffId  quién atiende: `false`, la misma persona (o quien pueda si ya no atiende ese
     *                                      servicio); null, la misma si puede y si no, cualquiera; o esa persona
     *
     * @throws SlotTaken
     * @throws BookingBusy
     * @throws PackageExpires el cliente la quiere para después de que vence su paquete (0.83.0)
     * @throws InvalidArgumentException ya se canceló o ya pasó
     */
    public function reschedule(Workspace $workspace, Appointment $appointment, CarbonImmutable $start, string $by, bool $confirmedInChat = false,
        bool $team = false, bool $otherTime = false, string|false|null $staffId = false): Appointment
    {
        if (! $appointment->isActive()) {
            throw new InvalidArgumentException(__('Esta cita ya no se puede cambiar.'));
        }
        $service = BookingService::query()->findOrFail($appointment->service_id);
        $start = $start->utc()->startOfMinute();
        $from = CarbonImmutable::instance($appointment->starts_at);
        $before = $appointment->staff_id;
        $package = $by === 'contact' ? PackageReturn::purchase($appointment) : null;
        if ($package !== null && $start->isAfter($from) && ! $package->allowsAt($start)) {
            throw new PackageExpires(PackageTexts::tooLate($workspace, $package));
        }
        // Mientras se revisa, la cita no ocupa su propio horario.
        $slots = ($team ? $this->slots->forTeam() : $this->slots)->ignoring($appointment)->askingOnce();
        $any = $team && $otherTime;
        $find = function () use ($workspace, $service, $start, $slots, $staffId, $any, &$before): string|null|false {
            $same = $slots->keeper($service, $before);
            $who = match (true) {
                is_string($staffId) => [$staffId],
                $staffId === null && $same !== null => [$same, null],
                default => [$same],
            };
            foreach ($any && $start->isPast() ? [] : $who as $person) {
                $free = $any ? $slots->openAt($workspace, $service, $start, $person) : $slots->freeAt($workspace, $service, $start, $person);
                if ($free !== false) {
                    return $free;
                }
            }

            return false;
        };
        $find(); // los calendarios de Google y Outlook se consultan antes del candado
        AgendaLock::run($workspace->id, function () use ($service, $appointment, $start, $slots, $find, $any, &$from, &$before): void {
            self::asItIsNow($appointment);
            [$from, $before] = [CarbonImmutable::instance($appointment->starts_at), $appointment->staff_id];
            $free = $find();
            if ($free === false || $slots->clashes($service, $start, $free)) {
                throw $any ? SlotTaken::otherTime($start) : new SlotTaken(__('Ese horario ya no está disponible. Elige otro.'));
            }
            $appointment->forceFill([
                // Una pagada sigue confirmada con la hora nueva (0.79.0): no vuelve a «Pendiente» ni se le pide confirmar.
                'starts_at' => $start, 'ends_at' => $start->addMinutes($service->duration_min), 'status' => RefundPolicy::paid($appointment) ? 'confirmed' : 'rescheduled',
                // El aviso del cambio cuenta como el último: los recordatorios siguen desde aquí.
                'staff_id' => $free, 'reminders' => ['rescheduled' => CarbonImmutable::now()->toIso8601String()],
            ])->save();
        });
        if ($before !== null && $before !== $appointment->staff_id) {
            $this->calendar->leave($workspace->id, $appointment, $before);
        }
        AppointmentEvents::rescheduled($workspace, $appointment, $from, $by);
        $this->calendar->afterChange($workspace->id, $appointment, $service);
        $this->notifier->send($workspace, $appointment, 'rescheduled', whatsapp: ! $confirmedInChat);

        return $appointment;
    }

    /**
     * La cita la atiende otra persona, a la misma hora (0.78.0). La elige el equipo: solo cuenta que esa persona dé el
     * servicio y no tenga otra cita o un compromiso en su calendario.
     */
    public function assign(Workspace $workspace, Appointment $appointment, BookingStaff $to, ?string $actorUserId = null): Appointment
    {
        if (! $appointment->isActive()) {
            throw new InvalidArgumentException(__('Esta cita ya no se puede cambiar.'));
        }
        if ($appointment->staff_id === $to->id) {
            return $appointment;
        }
        $service = BookingService::query()->findOrFail($appointment->service_id);
        $slots = $this->slots->forTeam()->ignoring($appointment)->askingOnce();
        if ($slots->keeper($service, $to->id) === null) {
            throw new InvalidArgumentException(__(':name no atiende :service. Cámbialo en Servicios o elige a otra persona.', ['name' => $to->name, 'service' => $service->name]));
        }
        $start = CarbonImmutable::instance($appointment->starts_at);
        $before = $appointment->staff_id;
        $hadLink = $appointment->meeting_url !== null;
        $slots->openAt($workspace, $service, $start, $to->id); // su calendario se consulta antes del candado
        AgendaLock::run($workspace->id, function () use ($workspace, $service, $appointment, $slots, $to, &$start, &$before): void {
            self::asItIsNow($appointment);
            [$start, $before] = [CarbonImmutable::instance($appointment->starts_at), $appointment->staff_id];
            if ($slots->openAt($workspace, $service, $start, $to->id) === false || $slots->clashes($service, $start, $to->id)) {
                throw new SlotTaken(__(':name ya tiene otra cita o un compromiso a esa hora. Elige a otra persona o cambia la hora.', ['name' => $to->name]));
            }
            $appointment->forceFill(['staff_id' => $to->id])->save();
        });
        if ($before !== null && $before !== $to->id) {
            $this->calendar->leave($workspace->id, $appointment, $before);
        }
        $this->settle($workspace, $appointment, $hadLink);
        NotifyAppointmentTeam::dispatch($workspace->id, $appointment->id, 'reassigned', 'staff', $actorUserId)->afterCommit();

        return $appointment;
    }

    /**
     * La cita como quedó mientras se revisaba la agenda (0.84.0), con su fila bloqueada hasta guardar el cambio: si la cancelaron en ese
     * momento, moverla la revivía y le avisaba al cliente de una cita que ya no tenía.
     */
    private static function asItIsNow(Appointment $appointment): void
    {
        $now = Appointment::query()->lockForUpdate()->find($appointment->id);
        if ($now === null || ! $now->isActive()) {
            throw new InvalidArgumentException(__('Esta cita ya no se puede cambiar.'));
        }
        $appointment->setRawAttributes($now->getAttributes(), true);
    }

    /**
     * Después de cambiar quién atiende: su calendario y, si la persona ya tenía el enlace de la videollamada, el
     * aviso con el nuevo (el de antes era de quien ya no la atiende).
     */
    public function settle(Workspace $workspace, Appointment $appointment, bool $hadLink): void
    {
        $service = BookingService::query()->findOrFail($appointment->service_id);
        $this->calendar->afterChange($workspace->id, $appointment, $service);
        if ($hadLink && CarbonImmutable::instance($appointment->starts_at)->isFuture()) {
            $this->notifier->send($workspace, $appointment, AppointmentNotifier::NEW_LINK);
        }
    }

    /**
     * Una cita pagada (0.79.0) queda «por devolver» (`refund_due`) si corresponde: cuando cancela el cliente, según la
     * anticipación del servicio (`RefundPolicy`); cuando cancela el negocio, sí, salvo que diga que no. La devolución la hace
     * una persona en la pasarela. Lo que se devuelve incluye lo que haya pagado del saldo (0.82.0, `RefundPolicy::pending`) y, si el
     * equipo decide devolver solo una parte (0.85.0, `refund_agreed`), nada más que esa. La sesión de un paquete vuelve en la misma
     * transacción (0.83.0).
     *
     * @param  'contact'|'staff'|'system'  $by
     * @param  bool|null  $refund  lo que respondió el equipo a «¿Le devuelves el pago?»; null: lo que corresponda. Si cancela el cliente, lo que
     *                             correspondía cuando lo pidió (0.90.0): lo que tarde el equipo en autorizarlo no lo paga él
     * @param  string|null  $part  «Sí, una parte»: cuánto le devuelve el equipo de lo que queda; null: todo. De los demás no se tiene en cuenta
     * @param  string|null  $expected  lo que quedaba cuando la persona decidió esa parte; null: no lo dijo
     *
     * @throws InvalidArgumentException ya no se puede cancelar, o esa parte ya no se puede acordar: no se canceló
     * @throws ValidationException la parte pasa de lo que queda: no se canceló
     */
    public function cancel(Workspace $workspace, Appointment $appointment, string $by, ?string $reason = null, bool $confirmedInChat = false, ?bool $refund = null,
        ?string $part = null, ?string $expected = null): Appointment
    {
        $service = BookingService::query()->find($appointment->service_id);
        $due = false;
        $cancelled = $this->balance->update($workspace, $appointment, function () use ($appointment, $service, $by, $refund, $reason, $part, $expected, &$due): bool {
            if ($appointment->status === 'cancelled') {
                return false;
            }
            if (! $appointment->isActive()) {
                throw new InvalidArgumentException(__('Esta cita ya no se puede cancelar.'));
            }
            $due = RefundPolicy::paid($appointment) && ($refund ?? ($by !== 'contact' || RefundPolicy::onCancel($appointment, $service)));
            $agreed = $by === 'staff' && $part !== null ? self::agreed($appointment, $due, $part, $expected) : null;
            if ($by !== 'contact' || ($refund ?? PackageReturn::onCancel($appointment, PackageReturn::purchase($appointment)))) {
                $this->packages->giveBack($appointment, byBusiness: $by !== 'contact', reason: $by !== 'contact' ? $reason : null);
            }
            $appointment->forceFill(['status' => 'cancelled'] + ($due ? ['payment_status' => 'refund_due', 'refund_agreed' => $agreed] : []));

            return true;
        });
        if (! $cancelled) {
            return $appointment;
        }
        if ($due) {
            [, $left, $owed] = RefundPolicy::figures($appointment);
            $this->audit->handle('appointment.refund_due', $appointment, ['amount' => $owed, 'currency' => $appointment->currency, 'by' => $by]
                + ($appointment->refund_agreed !== null ? ['kept' => Decimal::sub($left, $owed)] : []), $workspace->id);
        }
        AppointmentEvents::cancelled($workspace, $appointment, $by, $reason !== null ? mb_substr($reason, 0, 120) : null);
        SyncAppointmentCalendar::dispatch($workspace->id, $appointment->id)->afterCommit();
        $this->notifier->send($workspace, $appointment, 'cancelled', whatsapp: ! $confirmedInChat);

        return $appointment;
    }

    /**
     * Lo que el equipo acordó devolverle en total (0.85.0), contando lo que ya se le hubiera devuelto; null si es todo lo que queda. Con la
     * fila bloqueada: un pago que entra a la vez espera, y uno que ya entró cambia la cuenta que vio la persona.
     */
    private static function agreed(Appointment $appointment, bool $due, string $part, ?string $expected): ?string
    {
        $tally = $due ? RefundPolicy::tally($appointment) : null;
        if ($tally === null || (float) $tally['left'] <= 0) {
            throw new InvalidArgumentException(__('Esa cita no tiene un pago para devolver.'));
        }
        $left = ['left' => OrderActions::money($tally['left'], (string) $appointment->currency)];
        if ($expected !== null && ! Decimal::equals($expected, $tally['left'])) {
            throw new InvalidArgumentException(__('Esta cita cambió mientras la mirabas: lo que pagó ahora son :left. Revísala antes de cancelarla.', $left));
        }
        if ((float) $part > (float) $tally['left']) {
            throw ValidationException::withMessages(['refund_amount' => __('Lo más que puedes devolverle es :left: es lo que queda de lo que pagó.', $left)]);
        }

        return Decimal::equals($part, $tally['left']) ? null : Decimal::add($tally['returned'], $part);
    }

    /**
     * @param  'confirmed'|'completed'|'no_show'  $status
     * @param  'contact'|'staff'|'system'  $by  quién confirmó (`appointment.confirmed`, v8)
     * @param  bool  $announce  false (0.94.0): el evento lo manda después quien llama (`MarkVisits`), porque todavía se puede deshacer
     */
    public function mark(Workspace $workspace, Appointment $appointment, string $status, string $by = 'staff', bool $announce = true): Appointment
    {
        $marked = $this->balance->update($workspace, $appointment, function () use ($appointment, $status): bool {
            if ($appointment->status === $status) {
                return false;
            }
            if ($status === 'confirmed' && ! $appointment->isActive()) {
                throw new InvalidArgumentException(__('Esta cita ya no se puede confirmar.'));
            }
            if ($status !== 'confirmed' && $appointment->status === 'cancelled') {
                throw new InvalidArgumentException(__('Una cita cancelada no se puede marcar como cumplida ni como no asistida.'));
            }
            $appointment->status = $status;

            return true;
        });
        if (! $marked || ! $announce) {
            return $appointment;
        }
        if ($status === 'confirmed') {
            AppointmentEvents::confirmed($workspace, $appointment, $by);
        } else {
            AppointmentEvents::status($workspace, $appointment, $status);
        }

        return $appointment;
    }

    /**
     * Deshace lo que se marcó hace un momento (0.94.0, `MarkVisits`): vuelve al estado que tenía, con su saldo, si nadie la cambió después.
     *
     * @return bool false si ya no está como se marcó
     */
    public function unmark(Workspace $workspace, Appointment $appointment, string $marked, string $before): bool
    {
        return $this->balance->update($workspace, $appointment, function () use ($appointment, $marked, $before): bool {
            if ($appointment->status !== $marked) {
                return false;
            }
            $appointment->status = $before;

            return true;
        });
    }
}
