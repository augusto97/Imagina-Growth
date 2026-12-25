<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * De cuándo son los productos que salen de un archivo y cuánto se les puede creer (0.95.0, docs/diseno/en-cualquier-web.md §5). Hasta un día se dicen
 * como están; después se dice de cuándo son; con más de tres, un precio se confirma con una persona antes de darlo.
 */
final class FeedAge
{
    public const FRESH = 'fresh';

    public const OLD = 'old';

    public const STALE = 'stale';

    private const FRESH_HOURS = 24;

    private const STALE_DAYS = 3;

    public static function of(?CarbonInterface $at): string
    {
        return match (true) {
            self::unsure($at) => self::STALE,
            $at?->lt(now()->subHours(self::FRESH_HOURS)) === true => self::OLD,
            default => self::FRESH,
        };
    }

    /** ¿Ni el precio ni si hay se dan como seguros? Pasa de tres días, o la tienda nunca confirmó de cuándo son. */
    public static function unsure(?CarbonInterface $at): bool
    {
        return $at === null || $at->lt(self::unsureBefore());
    }

    /** Lo mismo, para una consulta. */
    public static function unsureBefore(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays(self::STALE_DAYS);
    }
}
