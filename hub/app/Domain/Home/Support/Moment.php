<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use Carbon\CarbonImmutable;

/** Una fecha con su hora, dicha para una persona en la zona del negocio (0.89.0): «hoy a las 3:20 p. m.», «mañana a las 7:00 a. m.», «el lunes 28 de diciembre a las 8:00 a. m.». */
final class Moment
{
    public static function words(CarbonImmutable $at, string $timezone, ?CarbonImmutable $now = null): string
    {
        $at = $at->setTimezone($timezone);
        $today = ($now ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $time = self::time($at);

        return match (true) {
            $at->isSameDay($today) => __('brief.when.today', ['time' => $time]),
            $at->isSameDay($today->addDay()) => __('brief.when.tomorrow', ['time' => $time]),
            default => __('brief.when.day', ['day' => self::day($at), 'time' => $time]),
        };
    }

    /** «lunes 28 de diciembre» */
    public static function day(CarbonImmutable $at): string
    {
        return $at->isoFormat('dddd D [de] MMMM');
    }

    /** «3:20 p. m.», con espacios que no se parten: en un renglón corto baja completa. */
    public static function time(CarbonImmutable $at): string
    {
        return str_replace(' ', "\u{00A0}", $at->format('g:i').' '.($at->hour < 12 ? __('a. m.') : __('p. m.')));
    }
}
