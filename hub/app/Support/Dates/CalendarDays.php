<?php

declare(strict_types=1);

namespace App\Support\Dates;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Throwable;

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

    /** «10 de mayo» para una fecha del calendario (AAAA-MM-DD, sin hora ni zona), como se dice en un texto. */
    public static function inWords(string $date): string
    {
        $day = CarbonImmutable::parse($date)->locale('es');

        return $day instanceof CarbonImmutable ? $day->translatedFormat('j \\d\\e F') : $date;
    }

    /**
     * El periodo en palabras (0.61.0), sin repetir el mes ni el año: «del 1 al 15 de diciembre de 2026», «del 16 de noviembre al
     * 15 de diciembre de 2026». Con fechas que no se entienden, tal cual llegaron.
     */
    public static function span(string $from, string $to): string
    {
        $day = '/^\d{4}-\d{2}-\d{2}/';
        try {
            if (preg_match($day, $from) !== 1 || preg_match($day, $to) !== 1) {
                throw new InvalidArgumentException('fecha');
            }
            $a = CarbonImmutable::parse(substr($from, 0, 10));
            $b = CarbonImmutable::parse(substr($to, 0, 10));
        } catch (Throwable) {
            return __('del :from al :to', ['from' => $from, 'to' => $to]);
        }
        if ($a->isSameDay($b)) {
            return __('del :date', ['date' => $a->isoFormat('D [de] MMMM [de] YYYY')]);
        }
        $start = match (true) {
            $a->isSameMonth($b) => $a->isoFormat('D'),
            $a->isSameYear($b) => $a->isoFormat('D [de] MMMM'),
            default => $a->isoFormat('D [de] MMMM [de] YYYY'),
        };

        return __('del :from al :to', ['from' => $start, 'to' => $b->isoFormat('D [de] MMMM [de] YYYY')]);
    }

    /** La zona del negocio, o la de Colombia si no tiene una válida. */
    public static function zone(?string $timezone): string
    {
        return is_string($timezone) && $timezone !== '' && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : self::DEFAULT_TIMEZONE;
    }
}
