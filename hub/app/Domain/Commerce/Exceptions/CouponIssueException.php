<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Exceptions;

use App\Domain\Commerce\Models\CouponIssued;
use RuntimeException;
use Throwable;

/**
 * El sitio no pudo crear el cupón. `coupon` es el que quedó sin crear: quien no quiera que la persona se quede sin él lo
 * termina en la cola con su mismo código (`FinishCoupon::later`). Es null si no hay una tienda donde crearlo.
 */
final class CouponIssueException extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly ?CouponIssued $coupon = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
