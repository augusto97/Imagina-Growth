<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Jobs\FinishHandOver;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Notices\Actions\NotifyTeam;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pasa a otra persona las citas que vienen de alguien que deja la agenda (0.78.0). Cada una sigue a su hora; las que
 * chocan con algo de quien las recibe, o son de un servicio que no da, se quedan donde estaban y se dicen.
 *
 * El calendario de cada cita y el aviso al cliente con su enlace nuevo van en segundo plano (`FinishHandOver`).
 */
final class HandOverAppointments
{
    /** Lo ocupado de quien recibe se pide por tramos: Google no contesta rangos muy largos. */
    private const SPAN_DAYS = 30;

    public function __construct(private readonly SlotFinder $slots, private readonly StaffCalendar $calendars, private readonly NotifyTeam $notify) {}

    /** @return Builder<Appointment> las citas por atender de esa persona, desde ahora */
    public static function upcoming(?string $staffId = null): Builder
    {
        return Appointment::query()->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())
            ->when($staffId !== null, fn ($q) => $q->where('staff_id', $staffId));
    }

    /** @return array{moved: int, left: list<array{appointment: Appointment, reason: 'busy'|'service'}>} */
    public function handle(Workspace $workspace, BookingStaff $from, BookingStaff $to, ?string $actorUserId = null): array
    {
        $rows = self::upcoming($from->id)->orderBy('starts_at')->get();
        $services = BookingService::query()->whereIn('id', $rows->pluck('service_id')->unique())->get()->keyBy('id');
        $finder = $this->slots->forTeam();
        $left = [];
        $events = [];
        $moved = 0;
        foreach (self::spans($rows) as $span) {
            $first = CarbonImmutable::instance($span->firstOrFail()->starts_at)->startOfDay();
            $taken = $finder->occupied($to, $first, $first->addDays(self::SPAN_DAYS + 2));
            foreach ($span as $appointment) {
                $service = $services->get($appointment->service_id);
                if ($service === null || $finder->keeper($service, $to->id) === null) {
                    $left[] = ['appointment' => $appointment, 'reason' => 'service'];

                    continue;
                }
                $start = CarbonImmutable::instance($appointment->starts_at);
                $end = CarbonImmutable::instance($appointment->ends_at);
                $event = $appointment->external_calendar_event_id;
                $hadLink = $appointment->meeting_url !== null;
                $free = ! SlotFinder::conflicts($taken, $start, $end, $service->before(), $service->after()) && self::give($workspace, $finder, $service, $appointment, $start, $to);
                if (! $free) {
                    $left[] = ['appointment' => $appointment, 'reason' => 'busy'];

                    continue;
                }
                // Dos citas de quien se va, a la vez, no caben las dos en quien las recibe.
                $taken[] = [$start->getTimestamp(), $end->getTimestamp(), $service->before(), $service->after()];
                $moved++;
                if ($event !== null) {
                    $events[] = $event;
                }
                FinishHandOver::dispatch($workspace->id, $appointment->id, $hadLink)->afterCommit();
            }
        }
        $this->clearCalendar($from, $events);
        if ($moved > 0) {
            $this->tell($workspace, $from, $to, $moved, $actorUserId);
        }

        return ['moved' => $moved, 'left' => $left];
    }

    /** Con el candado de la agenda (0.79.0); si otra reserva lo tiene ocupado, la cita se queda donde estaba y se dice. */
    private static function give(Workspace $workspace, SlotFinder $finder, BookingService $service, Appointment $appointment, CarbonImmutable $start, BookingStaff $to): bool
    {
        try {
            return AgendaLock::run($workspace->id, fn (): bool => ! $finder->clashes($service, $start, $to->id)
                && $appointment->forceFill(['staff_id' => $to->id, 'external_calendar_event_id' => null, 'meeting_url' => null, 'meeting_provider' => null])->save());
        } catch (BookingBusy) {
            return false;
        }
    }

    /**
     * @param  Collection<int, Appointment>  $rows  en orden
     * @return list<Collection<int, Appointment>>
     */
    private static function spans(Collection $rows): array
    {
        $first = $rows->first();
        if ($first === null) {
            return [];
        }
        $zero = CarbonImmutable::instance($first->starts_at)->startOfDay()->getTimestamp();

        return array_values($rows->groupBy(fn (Appointment $a) => intdiv($a->starts_at->getTimestamp() - $zero, self::SPAN_DAYS * 86400))
            ->map(fn (Collection $g) => $g->values())->all());
    }

    /**
     * Los eventos salen del calendario de quien se va mientras todavía está conectado; si no responde, se quedan allá.
     *
     * @param  list<string>  $events
     */
    private function clearCalendar(BookingStaff $from, array $events): void
    {
        $driver = $events !== [] && $from->calendarStatus() === 'ok' ? $this->calendars->driver($from) : null;
        if ($driver === null) {
            return;
        }
        try {
            $driver->deleteMany($from, $events);
        } catch (Throwable $e) {
            Log::notice('igr.bookings.calendar_leave_failed', ['staff' => $from->id, 'error' => class_basename($e)]);
        }
    }

    /** Un solo aviso a quien las recibe (y a los administradores que siguen toda la agenda). */
    private function tell(Workspace $workspace, BookingStaff $from, BookingStaff $to, int $moved, ?string $actorUserId): void
    {
        try {
            $this->notify->handle($workspace, new TeamNotice(
                kind: 'appointment.reassigned',
                group: 'appointments',
                title: trans_choice(':name recibió :count cita|:name recibió :count citas', $moved, ['name' => $to->name]),
                body: __('Eran de :from, que ya no atiende. Siguen a la misma hora.', ['from' => $from->name]),
                path: 'agenda',
                dedupe: 'handover:'.$from->id.':'.$to->id.':'.now()->getTimestamp(),
                userIds: $to->user_id !== null ? [(string) $to->user_id] : [],
                emails: $to->user_id === null && is_string($to->email) && $to->email !== '' ? [['name' => $to->name, 'email' => $to->email]] : [],
                excludeUserId: $actorUserId,
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
