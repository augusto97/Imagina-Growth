<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Bookings\Google\BusyTimes;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;

/**
 * Horarios libres de un servicio (M18). Cada persona usa su horario semanal o,
 * si no tiene, el del negocio, en su zona horaria. Se descuentan los festivos del
 * país (salvo una excepción con horario para ese día), las excepciones, las citas
 * que ocupan el horario con su tiempo libre antes y después, lo ocupado en Google
 * Calendar, la anticipación mínima, el máximo de días y el tope de citas del día.
 * Los horarios salen cada `BookingService::interval()` minutos (0.59.0). Un día que el
 * negocio cierra se cierra también para quien tiene horario propio, salvo que esa
 * persona tenga su propia excepción para esa fecha (0.78.0).
 *
 * Tiempo libre (0.59.0): el horario nuevo, con el tiempo antes y después de su
 * servicio, no puede pisar otra cita; y la otra cita, con el suyo, no puede pisar
 * el horario nuevo. Los dos tiempos libres sí se pueden juntar (`conflicts`).
 *
 * Para el equipo (0.78.0, `forTeam`) la anticipación mínima y el tope del día no quitan horarios: van marcados en
 * `skips` para avisar antes de agendar. «Otra hora» (`openAt`) no mira el horario de atención, solo lo ocupado.
 *
 * Una hora apartada que espera el pago (0.79.0, `BookingHold`) ocupa el horario igual que una cita, con su tiempo libre y
 * en el tope del día, solo mientras sigue vigente: vencida, el horario vuelve a salir aunque nadie la haya marcado.
 */
final class SlotFinder
{
    /** El tiempo libre más largo que se puede configurar (minutos): hasta dónde hay que mirar alrededor de un horario. */
    public const MAX_BUFFER = 240;

    private Appointment|BookingHold|null $ignore = null;

    private bool $team = false;

    /** @var array<string, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>|null */
    private ?array $asked = null;

    public function __construct(private readonly BusyTimes $busy) {}

    /**
     * Una copia que no cuenta como ocupado el horario de esa cita (para reprogramarla) o de esa hora apartada (para
     * moverla o confirmarla, 0.79.0). Comparten el ID: sirve para las dos.
     */
    public function ignoring(Appointment|BookingHold|null $own): self
    {
        $copy = clone $this;
        $copy->ignore = $own;

        return $copy;
    }

    /**
     * Una copia que le pregunta una sola vez a cada calendario (0.79.0): se revisa la hora antes de tomar el candado de la
     * agenda y, adentro, no se espera a Google ni a Outlook con todo el negocio en fila.
     */
    public function askingOnce(): self
    {
        $copy = clone $this;
        $copy->asked = [];

        return $copy;
    }

    /** Una copia para quien agenda desde el panel: la anticipación y el tope del día avisan, no impiden. */
    public function forTeam(): self
    {
        $copy = clone $this;
        $copy->team = true;

        return $copy;
    }

    /**
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, staff_id: string|null, skips?: list<'notice'|'day_full'>}> en UTC, ordenados
     */
    public function slots(Workspace $workspace, BookingService $service, CarbonImmutable $fromDate, int $days, ?string $staffId = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $notice = $now->addHours($service->min_notice_hours);
        $earliest = $this->team ? $now : $notice;
        $latest = $now->addDays($service->max_days_ahead)->endOfDay();
        $staff = $this->staffFor($service, $staffId);
        $step = $service->interval();
        $business = BookingAvailability::query()->whereNull('staff_id')->get();
        $bizTz = $workspace->timezone ?: 'America/Bogota';
        $full = $this->fullDays($service, $fromDate, $days, $bizTz);
        $out = [];
        foreach ($staff as $person) {
            $tz = $person?->timezone ?: $bizTz;
            $own = $person !== null ? BookingAvailability::query()->where('staff_id', $person->id)->get() : collect();
            $rows = $own->isNotEmpty() ? $own : $business;
            $rangeStart = CarbonImmutable::parse($fromDate->toDateString(), $tz)->startOfDay();
            $rangeEnd = $rangeStart->addDays(max(1, $days));
            $taken = $this->occupied($person, $rangeStart->utc(), $rangeEnd->utc());
            for ($d = 0; $d < max(1, $days); $d++) {
                $date = $rangeStart->addDays($d);
                $shut = $own->isNotEmpty() && self::closedOn($business, $date->toDateString());
                foreach ($this->windows($rows, $date, (string) ($workspace->country ?: 'CO'), $shut) as [$start, $end]) {
                    for ($t = $start; $t->addMinutes($service->duration_min)->lessThanOrEqualTo($end); $t = $t->addMinutes($step)) {
                        $slotEnd = $t->addMinutes($service->duration_min);
                        $dayFull = isset($full[$t->setTimezone($bizTz)->toDateString()]);
                        if ($t->lessThan($earliest) || $t->greaterThan($latest) || ($dayFull && ! $this->team)
                            || self::conflicts($taken, $t, $slotEnd, $service->before(), $service->after())) {
                            continue;
                        }
                        $slot = ['start' => $t->utc(), 'end' => $slotEnd->utc(), 'staff_id' => $person?->id];
                        if ($this->team) {
                            $slot['skips'] = [...($t->lessThan($notice) ? ['notice'] : []), ...($dayFull ? ['day_full'] : [])];
                        }
                        $out[] = $slot;
                    }
                }
            }
        }
        usort($out, fn (array $a, array $b) => [$a['start']->getTimestamp(), (string) $a['staff_id']] <=> [$b['start']->getTimestamp(), (string) $b['staff_id']]);

        return $out;
    }

    /** ¿Está libre ese inicio para esa persona (o para alguien, si no se dice)? Devuelve la persona o false. */
    public function freeAt(Workspace $workspace, BookingService $service, CarbonImmutable $start, ?string $staffId, ?CarbonImmutable $now = null): string|null|false
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        foreach ($this->slots($workspace, $service, $start->setTimezone($tz)->subDay(), 3, $staffId, $now) as $slot) {
            if ($slot['start']->equalTo($start)) {
                return $slot['staff_id'];
            }
        }

        return false;
    }

    /**
     * «Otra hora» del equipo (0.78.0): ¿quién puede a esa hora aunque esté fuera del horario de atención? Solo cuenta lo
     * ocupado: otra cita con su tiempo libre o lo que tenga en su calendario. Devuelve la persona o false.
     */
    public function openAt(Workspace $workspace, BookingService $service, CarbonImmutable $start, ?string $staffId): string|null|false
    {
        $end = $start->addMinutes($service->duration_min);
        foreach ($this->staffFor($service, $staffId) as $person) {
            $day = $start->setTimezone($person?->timezone ?: ($workspace->timezone ?: 'America/Bogota'))->startOfDay();
            if (! self::conflicts($this->occupied($person, $day->utc(), $day->addDays(2)->utc()), $start, $end, $service->before(), $service->after())) {
                return $person?->id;
            }
        }

        return false;
    }

    /** Quien tiene la cita si todavía atiende ese servicio; null si ya no (0.78.0): entonces sirve cualquiera. */
    public function keeper(BookingService $service, ?string $staffId): ?string
    {
        return $staffId !== null && $this->staffFor($service, $staffId) !== [] ? $staffId : null;
    }

    /**
     * Revisión final, dentro de la transacción, contra las citas y las horas apartadas que se acaban de crear en otra
     * petición.
     */
    public function clashes(BookingService $service, CarbonImmutable $start, ?string $staffId): bool
    {
        $end = $start->addMinutes($service->duration_min);
        $near = [];
        foreach ([Appointment::query()->whereIn('status', Appointment::ACTIVE), BookingHold::query()->live()] as $query) {
            $near = [...$near, ...$query->where('starts_at', '<', $end->addMinutes(self::MAX_BUFFER))->where('ends_at', '>', $start->subMinutes(self::MAX_BUFFER))
                ->when($staffId === null, fn ($q) => $q->whereNull('staff_id'), fn ($q) => $q->where('staff_id', $staffId))
                ->when($this->ignore !== null, fn ($q) => $q->whereKeyNot($this->ignore?->getKey()))
                ->lockForUpdate()->get(['id', 'starts_at', 'ends_at', 'service_id'])->all()];
        }

        return self::conflicts(self::padded($near), $start, $end, $service->before(), $service->after());
    }

    /**
     * Lo ocupado de una persona (o del negocio sin personas): sus citas, las horas apartadas y lo de su calendario.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int, 3: int}>
     */
    public function occupied(?BookingStaff $person, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $taken = $this->taken($person?->id, $from, $to);
        foreach ($person !== null ? $this->busyOf($person, $from, $to) : [] as $b) {
            if ($this->ignore instanceof Appointment && $b[0]->equalTo($this->ignore->starts_at) && $b[1]->equalTo($this->ignore->ends_at)) {
                continue; // el evento de Google de la misma cita
            }
            $taken[] = [$b[0], $b[1], 0, 0];
        }

        return $taken;
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    private function busyOf(BookingStaff $person, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($this->asked === null) {
            return $this->busy->forStaff($person, $from, $to);
        }

        return $this->asked[$person->id.':'.$from->getTimestamp().':'.$to->getTimestamp()] ??= $this->busy->forStaff($person, $from, $to);
    }

    /** @return list<BookingStaff|null> */
    private function staffFor(BookingService $service, ?string $staffId): array
    {
        $query = BookingStaff::query()->where('active', true)->orderBy('created_at');
        $ids = array_values(array_filter((array) $service->staff_ids));
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }
        if ($staffId !== null) {
            $query->whereKey($staffId);
        }
        $staff = $query->get()->all();
        if ($staff === [] && $staffId === null && BookingStaff::query()->count() === 0) {
            return [null]; // negocio sin personas: un solo calendario con el horario del negocio
        }

        return array_values($staff);
    }

    /**
     * Franjas del día en la zona de la persona: sus excepciones mandan; un festivo o un cierre del negocio cierran.
     *
     * @param  iterable<BookingAvailability>  $rows
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function windows(iterable $rows, CarbonImmutable $date, string $country, bool $shut = false): array
    {
        $day = $date->toDateString();
        $special = null;
        $weekly = [];
        foreach ($rows as $row) {
            foreach ((array) $row->exceptions as $ex) {
                if (($ex['date'] ?? null) !== $day) {
                    continue;
                }
                if (! empty($ex['closed'])) {
                    return [];
                }
                if (isset($ex['start'], $ex['end'])) {
                    $special[] = [self::at($date, (string) $ex['start']), self::at($date, (string) $ex['end'])];
                }
            }
            if ($row->weekday === $date->isoWeekday()) {
                $weekly[] = [self::at($date, (string) $row->start_time), self::at($date, (string) $row->end_time)];
            }
        }
        if ($special !== null) {
            return $special;
        }
        if ($shut || Holidays::isHoliday($country, $date)) {
            return [];
        }
        usort($weekly, fn ($a, $b) => $a[0] <=> $b[0]);

        return $weekly;
    }

    /** @param iterable<BookingAvailability> $rows */
    private static function closedOn(iterable $rows, string $day): bool
    {
        foreach ($rows as $row) {
            foreach ((array) $row->exceptions as $ex) {
                if (($ex['date'] ?? null) === $day && ! empty($ex['closed'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Citas y horas apartadas vigentes que ocupan el horario, con el tiempo libre antes y después de su propio servicio.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int, 3: int}> inicio, fin, minutos libres antes y después
     */
    private function taken(?string $staffId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $pad = self::MAX_BUFFER;
        $rows = [];
        foreach ([Appointment::query()->whereIn('status', Appointment::ACTIVE), BookingHold::query()->live()] as $query) {
            $query->where('starts_at', '<', $to->addMinutes($pad))->where('ends_at', '>', $from->subMinutes($pad));
            $staffId === null ? $query->whereNull('staff_id') : $query->where('staff_id', $staffId);
            if ($this->ignore !== null) {
                $query->whereKeyNot($this->ignore->getKey());
            }
            $rows = [...$rows, ...$query->get(['starts_at', 'ends_at', 'service_id'])->all()];
        }

        return self::padded($rows);
    }

    /**
     * Las citas y las horas apartadas con el tiempo libre de su servicio.
     *
     * @param  iterable<Appointment|BookingHold>  $rows
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int, 3: int}>
     */
    public static function padded(iterable $rows): array
    {
        $list = is_array($rows) ? $rows : iterator_to_array($rows, false);
        $ids = array_values(array_unique(array_map(fn (Appointment|BookingHold $a) => (string) $a->service_id, $list)));
        $buffers = $ids === [] ? collect() : BookingService::query()->whereIn('id', $ids)->get(['id', 'buffer_min', 'buffer_before_min'])->keyBy('id');

        return array_values(array_map(function (Appointment|BookingHold $a) use ($buffers): array {
            $service = $buffers->get($a->service_id);

            return [CarbonImmutable::instance($a->starts_at), CarbonImmutable::instance($a->ends_at), $service?->before() ?? 0, $service?->after() ?? 0];
        }, $list));
    }

    /**
     * ¿El horario nuevo [start, end), con sus minutos libres antes y después, choca con alguna de esas citas?
     *
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int, 3: int}>  $taken
     */
    public static function conflicts(array $taken, CarbonImmutable $start, CarbonImmutable $end, int $before, int $after): bool
    {
        foreach ($taken as [$a, $b, $aBefore, $aAfter]) {
            // El horario con su tiempo libre pisa la cita, o la cita con el suyo pisa el horario.
            if (($start->subMinutes($before)->lessThan($b) && $end->addMinutes($after)->greaterThan($a))
                || ($start->lessThan($b->addMinutes($aAfter)) && $end->greaterThan($a->subMinutes($aBefore)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Días (en la zona del negocio) en los que el servicio ya llegó a su tope de citas y horas apartadas (`max_per_day`).
     *
     * @return array<string, true>
     */
    private function fullDays(BookingService $service, CarbonImmutable $fromDate, int $days, string $tz): array
    {
        $max = (int) ($service->max_per_day ?? 0);
        if ($max <= 0) {
            return [];
        }
        $from = CarbonImmutable::parse($fromDate->toDateString(), $tz)->startOfDay()->subDay();
        $to = $from->addDays(max(1, $days) + 2);
        $count = [];
        foreach ([Appointment::query()->whereIn('status', Appointment::ACTIVE), BookingHold::query()->live()] as $query) {
            $query->where('service_id', $service->id)->where('starts_at', '>=', $from->utc())->where('starts_at', '<', $to->utc());
            if ($this->ignore !== null) {
                $query->whereKeyNot($this->ignore->getKey());
            }
            foreach ($query->pluck('starts_at') as $at) {
                $day = CarbonImmutable::instance($at)->setTimezone($tz)->toDateString();
                $count[$day] = ($count[$day] ?? 0) + 1;
            }
        }

        return array_map(fn () => true, array_filter($count, fn (int $n) => $n >= $max));
    }

    private static function at(CarbonImmutable $date, string $time): CarbonImmutable
    {
        [$h, $m] = array_map('intval', array_pad(explode(':', $time), 2, '0'));

        return $date->setTime($h, $m);
    }
}
