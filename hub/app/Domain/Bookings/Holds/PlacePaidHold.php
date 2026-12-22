<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Le pone hora a un pago que se quedó sin ella (0.79.0, `unplaced` → `booked`): la elige la persona en su página o en el
 * chat, o la pone el equipo. No se cobra otra vez y no mira el plan ni las reglas del servicio: ya está pagado. Tocar dos
 * veces deja una sola cita.
 */
final class PlacePaidHold
{
    public function __construct(private readonly SlotFinder $slots, private readonly FinishPaidHold $finish, private readonly RecordAuditLog $audit) {}

    /**
     * @param  string|null  $staffId  quien atiende; null: cualquiera que esté libre
     * @param  bool  $team  desde el panel: sin anticipación mínima ni tope del día; con `otherTime`, tampoco horario de atención
     * @param  bool  $confirmedInChat  quien llama ya le responde en el chat: solo sale el correo
     *
     * @throws SlotTaken esa hora no está libre
     * @throws BookingBusy
     * @throws InvalidArgumentException ese pago ya tiene su cita o se devolvió
     */
    public function handle(Workspace $ws, BookingHold $hold, CarbonImmutable $start, ?string $staffId = null, bool $team = false, bool $otherTime = false,
        bool $confirmedInChat = false, ?string $userId = null): Appointment
    {
        $service = BookingService::query()->find($hold->service_id);
        if ($service === null) {
            throw new InvalidArgumentException(__('Ese servicio ya no existe. Devuélvele el pago o agéndale otro.'));
        }
        $start = $start->utc()->startOfMinute();
        $slots = ($team ? $this->slots->forTeam() : $this->slots)->askingOnce();
        $any = $team && $otherTime;
        $free = fn (): string|null|false => $any ? ($start->isPast() ? false : $slots->openAt($ws, $service, $start, $staffId)) : $slots->freeAt($ws, $service, $start, $staffId);
        $free(); // los calendarios se consultan antes del candado

        return AgendaLock::hold($hold->id, function () use ($ws, $hold, $service, $start, $slots, $free, $any, $confirmedInChat, $userId): Appointment {
            [$fresh, $appointment] = AgendaLock::run($ws->id, function () use ($hold, $service, $start, $slots, $free, $any): array {
                $fresh = BookingHold::query()->lockForUpdate()->findOrFail($hold->id);
                if ($fresh->status !== 'unplaced') {
                    throw new InvalidArgumentException($fresh->status === 'booked' ? __('Ese pago ya tiene su cita.') : __('Ese pago ya no se puede usar.'));
                }
                $who = $free();
                if ($who === false || $slots->clashes($service, $start, $who)) {
                    throw $any ? SlotTaken::otherTime($start) : new SlotTaken(__('Ese horario ya no está disponible. Elige otro.'));
                }
                $fresh->forceFill(['starts_at' => $start, 'ends_at' => $start->addMinutes($service->duration_min), 'staff_id' => $who]);

                return [$fresh, PaidAppointment::create($fresh)];
            });
            $this->audit->handle('booking_hold.placed', $fresh, ['service' => $service->publicId()], $ws->id, null, $userId);
            $this->finish->handle($ws, $fresh, $appointment, $confirmedInChat);
            $hold->refresh();

            return $appointment;
        });
    }
}
