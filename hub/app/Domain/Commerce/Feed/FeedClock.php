<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed;

use Carbon\CarbonImmutable;

/** A qué hora se actualizan los productos de cada web (0.95.0): dos veces al día, repartidas para que no lleguen todas juntas a la cola. */
final class FeedClock
{
    private const EVERY = 720;

    public static function next(string $siteId, CarbonImmutable $now): CarbonImmutable
    {
        $slot = $now->utc()->startOfDay()->addMinutes(crc32($siteId) % self::EVERY);
        while ($slot->lte($now)) {
            $slot = $slot->addMinutes(self::EVERY);
        }

        return $slot;
    }
}
