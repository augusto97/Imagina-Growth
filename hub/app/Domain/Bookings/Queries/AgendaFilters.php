<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Queries;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Support\Ids\PrefixedId;
use Illuminate\Contracts\Database\Query\Builder;

/** Lo que se eligió ver en el calendario del panel (0.84.0): personas, servicios y estados. `null` es todo. */
final readonly class AgendaFilters
{
    /** Los estados como los agrupa el panel (`statusGroup`). */
    public const GROUPS = ['pending' => ['booked', 'rescheduled'], 'confirmed' => ['confirmed'], 'completed' => ['completed'], 'no_show' => ['no_show'], 'cancelled' => ['cancelled']];

    /** Las citas sin persona, en el filtro. */
    private const NOBODY = 'none';

    /**
     * @param  list<string>|null  $staff  IDs; '' es sin persona
     * @param  list<string>|null  $services
     * @param  list<string>|null  $groups  de `GROUPS`
     */
    private function __construct(public ?array $staff, public ?array $services, public ?array $groups) {}

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return array_fill_keys(['staff', 'services', 'statuses'], ['nullable', 'string', 'max:3000']);
    }

    /** @param array<string, mixed> $data los IDs públicos separados por comas */
    public static function from(array $data): self
    {
        $list = fn (string $key): ?array => is_string($data[$key] ?? null) && $data[$key] !== '' ? explode(',', $data[$key]) : null;
        // Un ID que no es de aquí se queda como uno que no tiene nadie: filtrar por él no puede mostrar todo.
        $ids = fn (?array $public, string $prefix): ?array => $public === null ? null
            : array_values(array_map(fn (string $id): string => $id === self::NOBODY ? '' : (PrefixedId::decode($prefix, $id) ?? '-'), $public));

        return new self($ids($list('staff'), BookingStaff::ID_PREFIX), $ids($list('services'), BookingService::ID_PREFIX), $list('statuses'));
    }

    /**
     * Personas y servicios; los estados van aparte, porque las horas apartadas no los tienen.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function apply(Builder $query): Builder
    {
        if ($this->staff !== null) {
            $query->where(fn (Builder $q) => $q->whereIn('staff_id', array_filter($this->staff))
                ->when(in_array('', $this->staff, true), fn (Builder $w) => $w->orWhereNull('staff_id')));
        }
        if ($this->services !== null) {
            $query->whereIn('service_id', $this->services);
        }

        return $query;
    }

    public function allows(?string $staffId, string $serviceId): bool
    {
        return ($this->staff === null || in_array((string) $staffId, $this->staff, true)) && ($this->services === null || in_array($serviceId, $this->services, true));
    }

    public function shows(string $group): bool
    {
        return $this->groups === null || in_array($group, $this->groups, true);
    }

    /** @return list<string> los estados de esos grupos */
    public function statuses(): array
    {
        return array_merge(...array_values(array_filter(self::GROUPS, fn (string $group): bool => $this->shows($group), ARRAY_FILTER_USE_KEY)));
    }

    public static function group(string $status): string
    {
        return in_array($status, self::GROUPS['pending'], true) ? 'pending' : $status;
    }
}
