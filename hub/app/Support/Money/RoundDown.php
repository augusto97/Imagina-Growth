<?php

declare(strict_types=1);

namespace App\Support\Money;

/** Redondeo de las cifras que se dicen con «cerca de» o «hasta»: hacia abajo, para no prometer de más (0.94.0). */
final class RoundDown
{
    /** Con dos cifras: 4.873.200 → 4.800.000 y 1,26 → 1,20. */
    public static function twoFigures(float $amount): float
    {
        if ($amount <= 0.0) {
            return 0.0;
        }
        $unit = 10 ** max(-2, (int) floor(log10($amount)) - 1);

        return round(floor($amount / $unit + 1e-9) * $unit, 2);
    }
}
