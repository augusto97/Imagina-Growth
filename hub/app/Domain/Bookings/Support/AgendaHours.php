<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;

/**
 * El horario en el que se agenda (M18). El del negocio es el de Tu negocio (`BusinessHours`), con sus festivos, salvo que el
 * negocio ponga otro para las citas (0.84.0, U5): antes eran dos horarios que no se hablaban, y el agente decía uno y
 * agendaba con el otro. Las fechas especiales de la agenda valen con cualquiera de los dos. Cada persona sigue el del
 * negocio o tiene uno propio.
 */
final readonly class AgendaHours
{
    /** El día de una fila que solo trae fechas especiales: ninguno de la semana. */
    private const NO_DAY = 0;

    /**
     * @param  list<BookingAvailability>  $business  la semana que rige (la de Tu negocio va sin guardar) y las fechas especiales
     * @param  array<string, list<BookingAvailability>>  $people  el horario propio de quien lo tiene
     * @param  bool  $own  el negocio puso otro horario para las citas
     * @param  bool  $openOnHolidays  la semana que rige es la de Tu negocio y ahí los festivos se atienden
     * @param  array<string, string|bool|null>|null  $general  el horario de Tu negocio, si lo puso
     */
    private function __construct(public array $business, public array $people, public bool $own, public bool $openOnHolidays, private ?array $general) {}

    /** @param  list<string>|null  $staffIds  de quiénes traer el horario propio; null, de todas las personas */
    public static function of(Workspace $workspace, ?array $staffIds = null): self
    {
        $general = BusinessHours::of($workspace);
        $week = $dates = $people = [];
        $rows = BookingAvailability::query()->when($staffIds !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('staff_id')->orWhereIn('staff_id', $staffIds)))
            ->orderBy('weekday')->orderBy('start_time')->get();
        foreach ($rows as $row) {
            if ($row->staff_id !== null) {
                $people[$row->staff_id][] = $row;
            } elseif ($row->dates_only) {
                $row->weekday = self::NO_DAY;
                $dates[] = $row;
            } else {
                $week[] = $row;
            }
        }
        $own = $week !== [];

        return new self([...($own ? $week : self::rows($workspace, $general)), ...$dates], $people, $own, ! $own && $general !== null && ! BusinessHours::closedOnHolidays($general), $general);
    }

    /** ¿Las citas usan otro horario y no es el mismo de Tu negocio (o ahí todavía no hay)? */
    public function differs(): bool
    {
        return $this->own && ($this->general === null || ! BusinessHours::closedOnHolidays($this->general) || self::week($this->business) !== self::weekOf($this->general));
    }

    /**
     * El horario de las citas en palabras, cuando no es el de Tu negocio: «Lunes a viernes de 8:00 a 12:00 y de 14:00 a
     * 18:00; sábado de 8:00 a 12:00.» Lo leen el agente con IA y Tu negocio.
     */
    public function text(): ?string
    {
        if (! $this->differs()) {
            return null;
        }
        $week = self::week($this->business);
        $parts = [];
        $from = 1;
        for ($day = 1; $day <= 7; $day++) {
            if ($day < 7 && ($week[$day + 1] ?? []) === ($week[$day] ?? [])) {
                continue;
            }
            if (($week[$day] ?? []) !== []) {
                $parts[] = self::words($from, $day, $week[$day]);
            }
            $from = $day + 1;
        }
        $holidays = $this->general !== null && ! BusinessHours::closedOnHolidays($this->general) ? ' '.__('En festivos no se agenda.') : '';

        return ucfirst(implode('; ', $parts)).'.'.$holidays;
    }

    /** Lo que el agente dice de las citas junto al horario de atención; null si es el mismo o no hay nada que agendar. */
    public static function forAgent(Workspace $workspace): ?string
    {
        $text = self::of($workspace, [])->text();

        return $text !== null && self::inUse() ? (string) __('Las citas se agendan en este horario: :horario', ['horario' => lcfirst($text)]) : null;
    }

    /** ¿Hay algo que se pueda agendar? */
    public static function inUse(): bool
    {
        return BookingService::query()->where('active', true)->exists();
    }

    /**
     * De dónde sale el horario del negocio, para el panel; `general` es el de Tu negocio, si lo puso.
     *
     * @return array{own: bool, differs: bool, general: array<string, string|bool|null>|null}
     */
    public function resource(): array
    {
        return ['own' => $this->own, 'differs' => $this->differs(), 'general' => $this->general];
    }

    /**
     * La semana de Tu negocio como franjas de la agenda, sin guardar.
     *
     * @param  array<string, string|bool|null>|null  $general
     * @return list<BookingAvailability>
     */
    private static function rows(Workspace $workspace, ?array $general): array
    {
        $rows = [];
        foreach ($general !== null ? self::weekOf($general) : [] as $day => $ranges) {
            foreach ($ranges as [$start, $end]) {
                $rows[] = new BookingAvailability(['workspace_id' => $workspace->id, 'weekday' => $day, 'start_time' => $start, 'end_time' => $end]);
            }
        }

        return $rows;
    }

    /**
     * Las franjas de cada día que abre, en orden.
     *
     * @param  iterable<BookingAvailability>  $rows
     * @return array<int, list<array{0: string, 1: string}>>
     */
    private static function week(iterable $rows): array
    {
        $week = [];
        foreach ($rows as $row) {
            if ($row->weekday !== self::NO_DAY) {
                $week[$row->weekday][] = [substr($row->start_time, 0, 5), substr($row->end_time, 0, 5)];
            }
        }
        foreach ($week as &$ranges) {
            sort($ranges);
        }
        ksort($week);

        return $week;
    }

    /**
     * @param  array<string, string|bool|null>  $general
     * @return array<int, list<array{0: string, 1: string}>>
     */
    private static function weekOf(array $general): array
    {
        $week = [];
        foreach (array_keys(BusinessHours::DAYS) as $day) {
            $range = BusinessHours::on($general, $day);
            if ($range !== null) {
                $week[$day] = [[$range['start'], $range['end']]];
            }
        }

        return $week;
    }

    /** @param  list<array{0: string, 1: string}>  $ranges */
    private static function words(int $from, int $to, array $ranges): string
    {
        [$a, $b] = [BusinessHours::dayName($from), BusinessHours::dayName($to)];
        $days = $from === $to ? $a : ($to - $from === 1 ? __(':a y :b', ['a' => $a, 'b' => $b]) : __(':a a :b', ['a' => $a, 'b' => $b]));
        $hours = array_map(fn (array $r): string => (string) __('de :desde a :hasta', ['desde' => BusinessHours::clock($r[0]), 'hasta' => BusinessHours::clock($r[1])]), $ranges);
        $last = (string) array_pop($hours);

        return $days.' '.($hours === [] ? $last : (string) __(':a y :b', ['a' => implode(', ', $hours), 'b' => $last]));
    }
}
