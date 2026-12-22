<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Exceptions;

use RuntimeException;

/** La pasarela no creó el enlace de pago (0.79.0): la hora ya se soltó y no quedó nada agendado. */
final class PaymentLinkFailed extends RuntimeException {}
