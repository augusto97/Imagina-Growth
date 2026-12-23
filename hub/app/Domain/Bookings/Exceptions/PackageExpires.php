<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Exceptions;

use InvalidArgumentException;

/** El cliente quiso mover una cita para después del día en que vence su paquete (0.83.0). El mensaje dice hasta cuándo puede. */
final class PackageExpires extends InvalidArgumentException {}
