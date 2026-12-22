<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\AppointmentEvents;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Notices\Jobs\NotifyAppointmentTeam;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cambios de una cita (M18): reprogramar (con las mismas reglas que agendar),
 * cambiar quién atiende (0.78.0), cancelar y marcar cumplida o no asistida. Cada cambio emite su evento, mueve
 * el calendario de quien atiende (`AppointmentCalendar`) y avisa a la persona cuando corresponde.
 */
final class ChangeAppointment
{
    public function __construct(private readonly SlotFinder $slots, private readonly AppointmentNotifier $notifier, private readonly AppointmentCalendar $calendar) {}

    /**
     * @param  'contact'|'staff'|'system'  $by
     * @param  bool  $confirmedInChat  el cambio se confirmó en el chat: el aviso sale solo por correo
     * @param  bool  $team  desde el panel (0.78.0): sin anticipación mínima ni tope del día; con `otherTime`, tampoco horario
     * @param  string|false|null  $staffId  quién atiende: `false`, la misma persona (o quien pueda si ya no atiende ese
     *                                      servicio); null, la misma si puede y si no, cualquiera; o esa persona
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
        // Mientras se revisa, la cita no ocupa su propio horario.
        $slots = ($team ? $this->slots->forTeam() : $this->slots)->ignoring($appointment);
        $same = $slots->keeper($service, $before);
        $who = match (true) {
            is_string($staffId) => [$staffId],
            $staffId === null && $same !== null => [$same, null],
            default => [$same],
        };
        $lock = Cache::lock('igr:booking:'.$workspace->id.':'.$service->id.':'.(count($who) === 1 && $who[0] !== null ? $who[0] : 'any'), 10);
        $lock->block(5, function () use ($workspace, $service, $appointment, $start, $slots, $who, $team, $otherTime) {
            DB::transaction(function () use ($workspace, $service, $appointment, $start, $slots, $who, $team, $otherTime) {
                $any = $team && $otherTime;
                $free = false;
                foreach ($any && $start->isPast() ? [] : $who as $person) {
                    $free = $any ? $slots->openAt($workspace, $service, $start, $person) : $slots->freeAt($workspace, $service, $start, $person);
                    if ($free !== false) {
                        break;
                    }
                }
                if ($free === false || $slots->clashes($service, $start, $free)) {
                    throw $any ? SlotTaken::otherTime($start) : new SlotTaken(__('Ese horario ya no está disponible. Elige otro.'));
                }
                $appointment->forceFill([
                    'starts_at' => $start, 'ends_at' => $start->addMinutes($service->duration_min), 'status' => 'rescheduled',
                    // El aviso del cambio cuenta como el último: los recordatorios siguen desde aquí.
                    'staff_id' => $free, 'reminders' => ['rescheduled' => CarbonImmutable::now()->toIso8601String()],
                ])->save();
            });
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
        $slots = $this->slots->forTeam()->ignoring($appointment);
        if ($slots->keeper($service, $to->id) === null) {
            throw new InvalidArgumentException(__(':name no atiende :service. Cámbialo en Servicios o elige a otra persona.', ['name' => $to->name, 'service' => $service->name]));
        }
        $start = CarbonImmutable::instance($appointment->starts_at);
        $before = $appointment->staff_id;
        $hadLink = $appointment->meeting_url !== null;
        Cache::lock('igr:booking:'.$workspace->id.':'.$service->id.':'.$to->id, 10)->block(5, function () use ($workspace, $service, $appointment, $start, $slots, $to) {
            DB::transaction(function () use ($workspace, $service, $appointment, $start, $slots, $to) {
                if ($slots->openAt($workspace, $service, $start, $to->id) === false || $slots->clashes($service, $start, $to->id)) {
                    throw new SlotTaken(__(':name ya tiene otra cita o un compromiso a esa hora. Elige a otra persona o cambia la hora.', ['name' => $to->name]));
                }
                $appointment->forceFill(['staff_id' => $to->id])->save();
            });
        });
        if ($before !== null) {
            $this->calendar->leave($workspace->id, $appointment, $before);
        }
        $this->settle($workspace, $appointment, $hadLink);
        NotifyAppointmentTeam::dispatch($workspace->id, $appointment->id, 'reassigned', 'staff', $actorUserId)->afterCommit();

        return $appointment;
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

    /** @param 'contact'|'staff'|'system' $by */
    public function cancel(Workspace $workspace, Appointment $appointment, string $by, ?string $reason = null, bool $confirmedInChat = false): Appointment
    {
        if ($appointment->status === 'cancelled') {
            return $appointment;
        }
        if (! $appointment->isActive()) {
            throw new InvalidArgumentException(__('Esta cita ya no se puede cancelar.'));
        }
        $appointment->forceFill(['status' => 'cancelled'])->save();
        AppointmentEvents::cancelled($workspace, $appointment, $by, $reason !== null ? mb_substr($reason, 0, 120) : null);
        SyncAppointmentCalendar::dispatch($workspace->id, $appointment->id)->afterCommit();
        $this->notifier->send($workspace, $appointment, 'cancelled', whatsapp: ! $confirmedInChat);

        return $appointment;
    }

    /**
     * @param  'confirmed'|'completed'|'no_show'  $status
     * @param  'contact'|'staff'|'system'  $by  quién confirmó (`appointment.confirmed`, v8)
     */
    public function mark(Workspace $workspace, Appointment $appointment, string $status, string $by = 'staff'): Appointment
    {
        if ($appointment->status === $status) {
            return $appointment;
        }
        if ($status === 'confirmed' && ! $appointment->isActive()) {
            throw new InvalidArgumentException(__('Esta cita ya no se puede confirmar.'));
        }
        if ($status !== 'confirmed' && $appointment->status === 'cancelled') {
            throw new InvalidArgumentException(__('Una cita cancelada no se puede marcar como cumplida ni como no asistida.'));
        }
        $appointment->forceFill(['status' => $status])->save();
        if ($status === 'confirmed') {
            AppointmentEvents::confirmed($workspace, $appointment, $by);
        } else {
            AppointmentEvents::status($workspace, $appointment, $status);
        }

        return $appointment;
    }
}
