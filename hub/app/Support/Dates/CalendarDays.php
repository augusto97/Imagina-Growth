<?php

declare(strict_types=1);

namespace App\Support\Dates;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Días de calendario en la zona del negocio (0.26.1, E15): «hoy» es la fecha de hoy allá, no las últimas 24 horas. Un
 * pedido de ayer a las 8 de la noche, visto hoy a las 10 de la mañana, es de ayer (1), no de hoy (0). Lo usan los
 * destacados del contacto y el resumen de su perfil; la interfaz lo dice como «Hoy», «Ayer» o «Hace N días».
 */
final class CalendarDays
{
    public const DEFAULT_TIMEZONE = 'America/Bogota';

    /** Cuántos días de calendario pasaron desde `$date` hasta hoy (0 = hoy, 1 = ayer); nunca negativo. */
    public static function since(CarbonInterface $date, ?string $timezone, ?CarbonInterface $now = null): int
    {
        $zone = self::zone($timezone);
        $today = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone($zone)->startOfDay();
        $day = CarbonImmutable::instance($date)->setTimezone($zone)->startOfDay();

        return max(0, (int) round($day->diffInDays($today, false)));
    }

    /** La zona del negocio, o la de Colombia si no tiene una válida. */
    public static function zone(?string $timezone): string
    {
        return is_string($timezone) && $timezone !== '' && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : self::DEFAULT_TIMEZONE;
    }
}
