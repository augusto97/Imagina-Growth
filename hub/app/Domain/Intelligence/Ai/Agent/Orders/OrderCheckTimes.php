<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Orders;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Cuándo se le pregunta a la tienda por un pedido que el agente prometió revisar (0.87.0, docs/diseno/agente-pregunta-equipo.md §3) y a
 * qué horas se le puede escribir a la persona: a las 2, a las 8 y a las 20 horas; de 7 a. m. a 9 p. m. donde vive.
 *
 * La última vez siempre hay algo que decirle, así que cae de día y antes de que se cierren las 24 horas de Meta.
 */
final class OrderCheckTimes
{
    private const HOURS = [2, 8, 20];

    private const DAY_START = 7;

    private const DAY_END = 21;

    /** Lo que se guarda antes de que se cierre la ventana: la revisión corre cada 10 minutos. */
    private const MARGIN_MINUTES = 30;

    /** La última revisión. */
    public const LAST = 2;

    /**
     * Cuándo toca la revisión número `$attempt` (desde 0), o null si ya se hicieron todas.
     *
     * @param  CarbonInterface|null  $windowEnds  hasta cuándo se le puede escribir libre; null en un canal sin ventana
     */
    public static function look(int $attempt, CarbonInterface $promisedAt, ?CarbonInterface $windowEnds, string $timezone): ?CarbonImmutable
    {
        $hours = self::HOURS[$attempt] ?? null;
        if ($hours === null) {
            return null;
        }
        $at = CarbonImmutable::instance($promisedAt)->addHours($hours)->setTimezone($timezone);
        if ($attempt < self::LAST || self::isDay($at, $timezone)) {
            return $at->utc();
        }
        $evening = $at->hour < self::DAY_START ? $at->subDay() : $at;
        $morning = $evening->addDay()->setTime(self::DAY_START, 0);
        $fits = $windowEnds === null || $morning->lessThanOrEqualTo(CarbonImmutable::instance($windowEnds)->subMinutes(self::MARGIN_MINUTES));

        return ($fits ? $morning : $evening->setTime(self::DAY_END - 1, 30))->utc();
    }

    /** ¿Es hora de escribirle? Un cambio de noche espera a la mañana. */
    public static function isDay(CarbonInterface $at, string $timezone): bool
    {
        $hour = CarbonImmutable::instance($at)->setTimezone($timezone)->hour;

        return $hour >= self::DAY_START && $hour < self::DAY_END;
    }
}
