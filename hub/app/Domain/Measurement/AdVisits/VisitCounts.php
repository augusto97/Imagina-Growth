<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Domain\Bookings\Support\VisitOutcome;

/**
 * Las citas de una fila (0.94.0). `visits` son las que se agendaron y no se cancelaron: siempre es la suma de las que llegaron, las que no,
 * las que están por venir y las que nadie ha marcado. Las canceladas van aparte: quien canceló y volvió a agendar tiene una sola.
 *
 * @phpstan-type Counts array{visits: int, arrived: int, missed: int, upcoming: int, unmarked: int, unmarked_old: int, cancelled: int, people: int}
 */
final class VisitCounts
{
    private int $visits = 0;

    /** @var array<string, int> */
    private array $by = [];

    private int $old = 0;

    /** @var array<string, true> quienes llegaron, una vez cada uno */
    private array $people = [];

    public function add(BookedVisit $visit): void
    {
        $this->by[$visit->outcome] = ($this->by[$visit->outcome] ?? 0) + 1;
        $this->visits += $visit->outcome === VisitOutcome::CANCELLED ? 0 : 1;
        $this->old += $visit->outcome === VisitOutcome::UNMARKED && $visit->old ? 1 : 0;
        if ($visit->outcome === VisitOutcome::ARRIVED) {
            $this->people[$visit->contactId] = true;
        }
    }

    /** @return Counts */
    public function all(): array
    {
        $of = fn (string $outcome): int => $this->by[$outcome] ?? 0;

        return ['visits' => $this->visits, 'arrived' => $of(VisitOutcome::ARRIVED), 'missed' => $of(VisitOutcome::MISSED), 'upcoming' => $of(VisitOutcome::UPCOMING),
            'unmarked' => $of(VisitOutcome::UNMARKED), 'unmarked_old' => $this->old, 'cancelled' => $of(VisitOutcome::CANCELLED), 'people' => count($this->people)];
    }
}
