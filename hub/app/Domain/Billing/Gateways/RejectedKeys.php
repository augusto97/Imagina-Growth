<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use Illuminate\Support\Facades\Cache;

/**
 * La pasarela dejó de aceptar las llaves de la plataforma (0.74.1): alguien las cambió o las revocó. Mientras tanto nadie
 * puede pagar ni se confirma ningún pago, así que se le avisa a la plataforma (`SubscriptionsCommand`) y sale en el
 * diagnóstico. Se olvida al probar bien la conexión, o solo a las pocas horas de que vuelvan a servir.
 */
final class RejectedKeys
{
    private const HOURS = 3;

    public static function remember(string $provider): void
    {
        Cache::put(self::key($provider), now()->getTimestamp(), now()->addHours(self::HOURS));
    }

    public static function forget(string $provider): void
    {
        Cache::forget(self::key($provider));
    }

    public static function is(string $provider): bool
    {
        return Cache::has(self::key($provider));
    }

    private static function key(string $provider): string
    {
        return 'igr:billing:rejected-keys:'.$provider;
    }
}
