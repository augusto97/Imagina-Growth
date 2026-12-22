<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use Carbon\CarbonImmutable;
use RuntimeException;

/** El horario ya no está disponible (otra persona lo tomó, o salió de la disponibilidad). */
final class SlotTaken extends RuntimeException
{
    /** «Otra hora» del equipo (0.78.0): solo falla si ya pasó o choca con otra cita. */
    public static function otherTime(CarbonImmutable $start): self
    {
        return new self($start->isPast()
            ? __('Esa hora ya pasó. Elige una que esté por venir.')
            : __('A esa hora ya hay otra cita o un compromiso en el calendario de quien atiende. Elige otra hora u otra persona.'));
    }
}
