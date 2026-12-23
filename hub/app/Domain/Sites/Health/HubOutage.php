<?php

declare(strict_types=1);

namespace App\Domain\Sites\Health;

use Illuminate\Support\Facades\Cache;

/**
 * ¿El que estuvo caído fue el hub? (0.84.0) Que una tienda no haya enviado mientras el hub no contestaba no dice nada de ella, y
 * después tarda en volver: el plugin espera cada vez más entre intentos. Lo preguntan las revisiones de cada diez minutos
 * (`igr:sites:health`, `igr:sites:settle-addresses`): sin una en la última hora y media, hubo una caída y por medio día no se
 * saca ninguna conclusión del silencio.
 */
final class HubOutage
{
    private const RAN = 'igr:sites:health:ran';

    private const SETTLING = 'igr:sites:health:settling';

    private const GAP_MINUTES = 90;

    private const SETTLE_HOURS = 13;

    public static function settling(): bool
    {
        if (Cache::get(self::RAN) === null) {
            Cache::put(self::SETTLING, 1, self::SETTLE_HOURS * 3600);
        }
        Cache::put(self::RAN, 1, self::GAP_MINUTES * 60);

        return Cache::get(self::SETTLING) !== null;
    }
}
