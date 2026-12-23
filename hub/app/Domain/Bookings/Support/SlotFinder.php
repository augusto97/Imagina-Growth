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
 *
 * Adentro todo son segundos (0.84.0): una consulta para lo ocupado de todas las personas, y de cada una los ratos en los que no puede
 * empezar una cita, juntos y en orden (`blocked`), que se recorren a la par de los horarios. Un mes con 10 personas y 16 citas al día
 * pasó de 12 segundos a menos de uno.
 */
final class SlotFinder
{
    /** El tiempo libre más largo que se puede configurar (minutos): hasta dónde hay que mirar alrededor de un horario. */
    public const MAX_BUFFER = 240;

    private Appointment|BookingHold|null $ignore = null;

    private bool $team = false;

    /** @var array<string, list<array{0: int, 1: int}>>|null */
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
        return array_map(function (array $free) use ($service): array {
            [$at, $who, $notice, $full] = $free;
            $start = CarbonImmutable::createFromTimestampUTC($at);
            $slot = ['start' => $start, 'end' => $start->addMinutes($service->duration_min), 'staff_id' => $who];

            return $this->team ? $slot + ['skips' => [...($notice ? ['notice'] : []), ...($full ? ['day_full'] : [])]] : $slot;
        }, $this->open($workspace, $service, $fromDate, $days, $staffId, $now));
    }

    /**
     * Las horas en las que alguien puede, sin repetir y en orden (0.84.0): lo que pinta la página, que no dice quién.
     *
     * @return list<int> en segundos (UTC)
     */
    public function starts(Workspace $workspace, BookingService $service, CarbonImmutable $fromDate, int $days, ?string $staffId = null, ?CarbonImmutable $now = null): array
    {
        return array_keys(array_column($this->open($workspace, $service, $fromDate, $days, $staffId, $now), 1, 0));
    }

    /** ¿Está libre ese inicio para esa persona (o para alguien, si no se dice)? Devuelve la persona o false. */
    public function freeAt(Workspace $workspace, BookingService $service, CarbonImmutable $start, ?string $staffId, ?CarbonImmutable $now = null): string|null|false
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        foreach ($this->open($workspace, $service, $start->setTimezone($tz)->subDay(), 3, $staffId, $now) as [$at, $who]) {
            if ($at === $start->getTimestamp()) {
                return $who;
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
        $who = [];
        foreach ($this->staffFor($service, $staffId) as $person) {
            $day = $start->setTimezone($person?->timezone ?: ($workspace->timezone ?: 'America/Bogota'))->startOfDay();
            $who[(string) $person?->id] = [$person, $day, $day->addDays(2)];
        }
        $taken = $this->taken($who);
        foreach ($who as $id => [$person]) {
            if (! self::conflicts($taken[$id], $start, $end, $service->before(), $service->after())) {
                return $person?->id;
            }
        }

        return false;
    }

    /**
     * Los horarios libres: cuándo empiezan (en segundos), con quién y lo que se salta el equipo (la anticipación, el tope del día).
     *
     * @return list<array{0: int, 1: string|null, 2: bool, 3: bool}> en orden
     */
    private function open(Workspace $workspace, BookingService $service, CarbonImmutable $fromDate, int $days, ?string $staffId, ?CarbonImmutable $now): array
    {
        $now ??= CarbonImmutable::now();
        $days = max(1, $days);
        $notice = self::from($now->addHours($service->min_notice_hours));
        $earliest = $this->team ? self::from($now) : $notice;
        $latest = $now->addDays($service->max_days_ahead)->endOfDay()->getTimestamp();
        [$long, $step] = [$service->duration_min * 60, $service->interval() * 60];
        $bizTz = $workspace->timezone ?: 'America/Bogota';
        $country = (string) ($workspace->country ?: 'CO');
        $who = [];
        foreach ($this->staffFor($service, $staffId) as $person) {
            $first = CarbonImmutable::parse($fromDate->toDateString(), $person?->timezone ?: $bizTz)->startOfDay();
            $who[(string) $person?->id] = [$person, $first, $first->addDays($days)];
        }
        $hours = AgendaHours::of($workspace, array_keys($who));
        $full = $this->fullDays($service, $fromDate, $days, $bizTz);
        $taken = $this->taken($who);
        $out = [];
        foreach ($who as $id => [$person, $first]) {
            $own = $hours->people[$id] ?? [];
            $blocked = self::blocked($taken[$id], $long, $service->before(), $service->after());
            for ($d = 0; $d < $days; $d++) {
                $date = $first->addDays($d);
                if ($date->getTimestamp() > $latest) {
                    break;
                }
                $shut = $own !== [] ? self::closedOn($hours->business, $date->toDateString()) || Holidays::isHoliday($country, $date) : ! $hours->openOnHolidays && Holidays::isHoliday($country, $date);
                foreach ($this->windows($own !== [] ? $own : $hours->business, $date, $shut) as [$start, $end]) {
                    $i = 0;
                    for ($t = $start->getTimestamp(), $last = min($latest, $end->getTimestamp() - $long); $t <= $last; $t += $step) {
                        while (isset($blocked[$i]) && $blocked[$i][1] <= $t) {
                            $i++;
                        }
                        if ($t < $earliest || (isset($blocked[$i]) && $blocked[$i][0] < $t)) {
                            continue;
                        }
                        $dayFull = self::within($full, $t);
                        if (! $dayFull || $this->team) {
                            $out[] = [$t, $person?->id, $t < $notice, $dayFull];
                        }
                    }
                }
            }
        }
        usort($out, fn (array $a, array $b) => [$a[0], (string) $a[1]] <=> [$b[0], (string) $b[1]]);

        return $out;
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

        return self::conflicts($this->rows([(string) $staffId], $start, $end, lock: true)[(string) $staffId] ?? [], $start, $end, $service->before(), $service->after());
    }

    /**
     * Lo ocupado de una persona (o del negocio sin personas): sus citas, las horas apartadas y lo de su calendario.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}> inicio y fin, en segundos, y los minutos libres antes y después
     */
    public function occupied(?BookingStaff $person, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->taken([(string) $person?->id => [$person, $from, $to]])[(string) $person?->id];
    }

    /**
     * Lo ocupado de varias personas: una consulta para todas y los calendarios preguntados a la vez.
     *
     * @param  array<string, array{0: BookingStaff|null, 1: CarbonImmutable, 2: CarbonImmutable}>  $who  por ID; '' es el negocio sin personas
     * @return array<string, list<array{0: int, 1: int, 2: int, 3: int}>>
     */
    private function taken(array $who): array
    {
        if ($who === []) {
            return [];
        }
        $rows = $this->rows(array_keys($who), min(array_column($who, 1)), max(array_column($who, 2)));
        $busy = $this->busyOf(array_filter($who, fn (array $w): bool => $w[0] !== null));
        $out = [];
        foreach (array_keys($who) as $id) {
            $out[$id] = $rows[$id] ?? [];
            foreach ($busy[$id] ?? [] as [$a, $b]) {
                if (! $this->isOwn($a, $b)) {
                    $out[$id][] = [$a, $b, 0, 0];
                }
            }
        }

        return $out;
    }

    /** ¿Es el evento del calendario de la misma cita que se está moviendo? */
    private function isOwn(int $start, int $end): bool
    {
        return $this->ignore instanceof Appointment && $this->ignore->isOwnEvent(CarbonImmutable::createFromTimestampUTC($start), CarbonImmutable::createFromTimestampUTC($end));
    }

    /**
     * @param  array<string, array{0: BookingStaff|null, 1: CarbonImmutable, 2: CarbonImmutable}>  $who
     * @return array<string, list<array{0: int, 1: int}>>
     */
    private function busyOf(array $who): array
    {
        $out = [];
        $ask = [];
        $key = fn (string $id): string => $id.':'.$who[$id][1]->getTimestamp().':'.$who[$id][2]->getTimestamp();
        foreach ($who as $id => [$person, $from, $to]) {
            if (isset($this->asked[$key($id)])) {
                $out[$id] = $this->asked[$key($id)];
            } elseif ($person !== null) {
                $ask[$id] = [$person, $from, $to];
            }
        }
        foreach ($ask !== [] ? $this->busy->forMany($ask) : [] as $id => $busy) {
            $out[$id] = $busy;
            if ($this->asked !== null) {
                $this->asked[$key($id)] = $busy;
            }
        }

        return $out;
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
     * Franjas del día en la zona de la persona: sus excepciones mandan; sin ellas, `$shut` (un festivo o un cierre del negocio) cierra.
     *
     * @param  iterable<BookingAvailability>  $rows
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function windows(iterable $rows, CarbonImmutable $date, bool $shut): array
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
        if ($shut) {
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
     * Citas y horas apartadas vigentes de esas personas ('' es sin persona) cerca de esas fechas, con el tiempo libre antes y después de su
     * propio servicio.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{0: int, 1: int, 2: int, 3: int}>> por persona: inicio y fin, en segundos, y sus minutos libres
     */
    private function rows(array $ids, CarbonImmutable $from, CarbonImmutable $to, bool $lock = false): array
    {
        $rows = [];
        foreach ([Appointment::query()->whereIn('status', Appointment::ACTIVE), BookingHold::query()->live()] as $query) {
            $rows = [...$rows, ...$query->where('starts_at', '<', $to->utc()->addMinutes(self::MAX_BUFFER))->where('ends_at', '>', $from->utc()->subMinutes(self::MAX_BUFFER))
                ->when($ids === [''], fn ($q) => $q->whereNull('staff_id'), fn ($q) => $q->whereIn('staff_id', $ids))
                ->when($this->ignore !== null, fn ($q) => $q->whereKeyNot($this->ignore?->getKey()))
                ->when($lock, fn ($q) => $q->lockForUpdate())
                ->toBase()->get(['staff_id', 'starts_at', 'ends_at', 'service_id'])->all()];
        }
        $services = array_values(array_unique(array_column($rows, 'service_id')));
        $free = [];
        foreach ($services !== [] ? BookingService::query()->whereIn('id', $services)->get(['id', 'buffer_min', 'buffer_before_min']) : [] as $service) {
            $free[$service->id] = [$service->before(), $service->after()];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->staff_id][] = [(int) strtotime($row->starts_at.' UTC'), (int) strtotime($row->ends_at.' UTC'), ...$free[$row->service_id] ?? [0, 0]];
        }

        return $out;
    }

    /**
     * ¿El horario nuevo [start, end), con sus minutos libres antes y después, choca con alguna de esas citas?
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $taken
     */
    public static function conflicts(array $taken, CarbonImmutable $start, CarbonImmutable $end, int $before, int $after): bool
    {
        $at = $start->getTimestamp();

        return self::within(self::blocked($taken, $end->getTimestamp() - $at, $before, $after), $at, open: true);
    }

    /**
     * Los ratos en los que no puede empezar una cita de esa duración, juntos y en orden. El horario con su tiempo libre no puede pisar
     * otra cita, ni esa cita con el suyo pisar el horario; los dos tiempos libres sí se pueden juntar. Los bordes sí están libres.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $taken
     * @param  int  $long  en segundos
     * @return list<array{0: int, 1: int}>
     */
    private static function blocked(array $taken, int $long, int $before, int $after): array
    {
        $ranges = array_map(fn (array $t): array => [$t[0] - $long - 60 * max($after, $t[2]), $t[1] + 60 * max($before, $t[3])], $taken);
        sort($ranges);
        $out = [];
        $open = null;
        foreach ($ranges as [$from, $to]) {
            if ($open !== null && $from < $open[1]) {
                $open[1] = max($open[1], $to);

                continue;
            }
            if ($open !== null) {
                $out[] = $open;
            }
            $open = [$from, $to];
        }

        return $open !== null ? [...$out, $open] : $out;
    }

    /**
     * ¿Está dentro de alguno de esos ratos? El final no cuenta; con `open`, el principio tampoco.
     *
     * @param  list<array{0: int, 1: int}>  $ranges
     */
    private static function within(array $ranges, int $at, bool $open = false): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($at < $to && ($open ? $at > $from : $at >= $from)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Días (en la zona del negocio) en los que el servicio ya llegó a su tope de citas y horas apartadas (`max_per_day`).
     *
     * @return list<array{0: int, 1: int}> cuándo empieza y termina cada uno, en segundos
     */
    private function fullDays(BookingService $service, CarbonImmutable $fromDate, int $days, string $tz): array
    {
        $max = (int) ($service->max_per_day ?? 0);
        if ($max <= 0) {
            return [];
        }
        $from = CarbonImmutable::parse($fromDate->toDateString(), $tz)->startOfDay()->subDay();
        $to = $from->addDays($days + 2);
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
        $full = array_map(fn (string $day) => CarbonImmutable::parse($day, $tz)->startOfDay(), array_keys(array_filter($count, fn (int $n) => $n >= $max)));

        return array_map(fn (CarbonImmutable $day): array => [$day->getTimestamp(), $day->addDay()->getTimestamp()], $full);
    }

    /** El primer segundo entero desde ese momento. */
    private static function from(CarbonImmutable $at): int
    {
        return $at->getTimestamp() + ($at->micro > 0 ? 1 : 0);
    }

    private static function at(CarbonImmutable $date, string $time): CarbonImmutable
    {
        [$h, $m] = array_map('intval', array_pad(explode(':', $time), 2, '0'));

        return $date->setTime($h, $m);
    }
}
