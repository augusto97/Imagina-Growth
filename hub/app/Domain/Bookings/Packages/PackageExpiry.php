<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Cuándo se avisa que un paquete está por vencer (0.83.0, docs/diseno/paquetes-sesiones.md §5): a los 30, 15, 7, 3 y 1 días, cada uno
 * una vez y solo al cruzarlo. Un paquete de 30 días no avisa el día que se compra.
 */
final class PackageExpiry
{
    /** De mayor a menor: los valores de `days_left` en `package.expiring`. */
    public const MARKS = [30, 15, 7, 3, 1];

    /** El aviso que corresponde hoy; null si falta más que el primero o ya venció. */
    public static function mark(CarbonInterface $expiresAt): ?int
    {
        $left = self::days($expiresAt);
        $mark = null;
        foreach (self::MARKS as $days) {
            if ($left !== null && $left <= $days) {
                $mark = $days;
            }
        }

        return $mark;
    }

    /** Los días de calendario que faltan (vence al final del día: el mismo día son 0); null si ya venció. */
    public static function days(CarbonInterface $expiresAt): ?int
    {
        $seconds = CarbonImmutable::now()->diffInSeconds($expiresAt, false);

        return $seconds > 0 ? (int) floor($seconds / 86400) : null;
    }
}
