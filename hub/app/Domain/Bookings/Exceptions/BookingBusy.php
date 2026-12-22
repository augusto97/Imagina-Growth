<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Exceptions;

use RuntimeException;

/** Otra petición está agendando en ese momento y no soltó el candado a tiempo (0.79.0): no se agendó nada, se puede volver a intentar. */
final class BookingBusy extends RuntimeException {}
