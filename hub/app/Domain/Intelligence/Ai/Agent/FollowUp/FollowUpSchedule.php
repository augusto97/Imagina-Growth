<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\FollowUp;

use Carbon\CarbonImmutable;

/**
 * Cuándo sale un seguimiento (0.73.0, modulos.md M11): `wait` horas después de nuestro último mensaje, siempre de día
 * (8:00 a 20:00) en la hora de la persona:
 *
 * - **Horas:** en cuanto pasan; si caen de noche, a las 8:00.
 * - **Al día siguiente:** si la ventana de 24 horas del canal se cierra antes, una hora antes de que se cierre (siempre que
 *   hayan pasado `MIN_GAP` horas): dentro de la ventana es un mensaje normal; después hace falta una plantilla que cobra Meta.
 * - **Uno o más días:** a la hora en que esa persona suele responder (`BestHour`), la primera desde que se cumple el plazo.
 *
 * Es solo el cálculo: el horario legal, los festivos y la frecuencia los pone `SendPolicy` al elegir por dónde sale.
 */
final class FollowUpSchedule
{
    public const DAY_START = 8;

    public const DAY_END = 20;

    /** Horas mínimas entre un mensaje y el siguiente cuando se adelanta para aprovechar la ventana de 24 horas. */
    public const MIN_GAP = 6;

    /** Hasta cuántas horas después de su momento puede salir (con esperas de días, un puente aplaza el marketing). */
    public const GRACE = 24;

    public const GRACE_DAYS = 96;

    /**
     * @param  CarbonImmutable  $last  nuestro último mensaje
     * @param  CarbonImmutable|null  $windowEnds  cuándo se cierra la ventana de 24 horas del canal (null: no tiene)
     * @param  int|null  $bestHour  la hora en que la persona suele responder (0–23), en `$tz`
     */
    public static function at(int $wait, CarbonImmutable $last, string $tz, ?CarbonImmutable $windowEnds = null, ?int $bestHour = null): CarbonImmutable
    {
        $base = $last->addHours($wait);
        if ($wait < 20) {
            return self::daytime($base, $tz);
        }
        if ($wait <= 24 && $windowEnds !== null && $windowEnds->greaterThan($last)) {
            $free = self::lastDaytime($windowEnds->subHour(), $tz);
            if ($free->greaterThanOrEqualTo($last->addHours(self::MIN_GAP)) && $free->lessThanOrEqualTo($base)) {
                return $free;
            }
        }
        if ($bestHour === null) {
            return self::daytime($base, $tz);
        }
        // Con tres horas de margen: «al día siguiente a las 10» no se vuelve dos días porque le escribimos a las 11.
        $hour = max(self::DAY_START, min(self::DAY_END - 1, $bestHour));
        $from = $base->subHours(3)->setTimezone($tz);
        $at = $from->setTime($hour, 0);

        return ($at->lessThan($from) ? $at->addDay() : $at)->utc();
    }

    /** El mismo momento si es de día; si no, las 8:00 siguientes. */
    public static function daytime(CarbonImmutable $at, string $tz): CarbonImmutable
    {
        $local = $at->setTimezone($tz);
        $hour = (int) $local->format('G');
        if ($hour >= self::DAY_START && $hour < self::DAY_END) {
            return $at->utc();
        }

        return ($hour < self::DAY_START ? $local : $local->addDay())->setTime(self::DAY_START, 0)->utc();
    }

    /** Hasta cuándo tiene sentido un mensaje que tocaba en `$at`. */
    public static function expires(int $wait, CarbonImmutable $at): CarbonImmutable
    {
        return $at->addHours($wait >= 20 ? self::GRACE_DAYS : self::GRACE);
    }

    /** El mismo momento si es de día; si no, media hora antes de que termine el día anterior. */
    private static function lastDaytime(CarbonImmutable $at, string $tz): CarbonImmutable
    {
        $local = $at->setTimezone($tz);
        $hour = (int) $local->format('G');
        if ($hour >= self::DAY_START && $hour < self::DAY_END) {
            return $at->utc();
        }

        return ($hour < self::DAY_START ? $local->subDay() : $local)->setTime(self::DAY_END - 1, 30)->utc();
    }
}
