<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

use Carbon\CarbonImmutable;

/**
 * Las fechas de una oferta (0.95.0): «2026-12-01T00:00-0500/2026-12-31T23:59-0500». Un día sin hora va completo, en la hora del negocio. Con fechas
 * que no se entienden la oferta no cuenta: es preferible cobrar menos de lo que se dijo que prometer un descuento que ya terminó.
 */
final class FeedOffer
{
    private const MOMENT = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?\s*(?:Z|[+-]\d{2}:?\d{2})?)?$/i';

    private function __construct(
        /** ¿Vale ahora? */
        public readonly bool $on,
        /** Cuándo empieza o termina: ahí cambia el precio. */
        public readonly ?CarbonImmutable $changes,
        public readonly bool $understood,
    ) {}

    public static function at(?string $dates, CarbonImmutable $now): self
    {
        $dates = trim((string) $dates);
        if ($dates === '') {
            return new self(true, null, true);
        }
        $parts = array_map(trim(...), explode('/', $dates));
        if (count($parts) !== 2 || $parts === ['', ''] || ! self::reads($parts[0]) || ! self::reads($parts[1])) {
            return new self(false, null, false);
        }
        $from = $parts[0] === '' ? null : CarbonImmutable::parse($parts[0], $now->tz);
        $until = $parts[1] === '' ? null : CarbonImmutable::parse($parts[1], $now->tz)->addDays(strlen($parts[1]) === 10 ? 1 : 0);
        $started = $from === null || $from->lte($now);
        $ended = $until !== null && $until->lte($now);
        $changes = $ended ? null : ($started ? $until : $from);

        return new self($started && ! $ended, $changes?->setTimezone($now->tz), true);
    }

    private static function reads(string $moment): bool
    {
        return $moment === '' || (preg_match(self::MOMENT, $moment) === 1 && checkdate((int) substr($moment, 5, 2), (int) substr($moment, 8, 2), (int) substr($moment, 0, 4)));
    }
}
