<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Exceptions;

use App\Domain\Bookings\Rules\BookingDecision;
use RuntimeException;

/**
 * Esa persona no puede agendar ese servicio (0.79.0): `decision->reason` dice por qué. El texto para mostrar lo pone cada
 * lugar: la página responde como si el servicio no existiera, el panel dice la regla y el chat pasa a una persona.
 */
final class BookingNotAllowed extends RuntimeException
{
    public function __construct(public readonly BookingDecision $decision)
    {
        parent::__construct('booking_not_allowed:'.($decision->reason ?? 'unknown'));
    }
}
