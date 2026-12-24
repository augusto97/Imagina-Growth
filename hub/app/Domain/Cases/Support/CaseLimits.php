<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Support\Net\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Los topes de las páginas públicas de los casos (0.91.0, `igr-public.cases`): contra quien quiera llenar de casos a un negocio, de archivos el
 * disco o de mensajes a otra persona. La red cuenta con su huella, nunca con la IP.
 */
final class CaseLimits
{
    /** ¿Cabe uno más? Lo cuenta si cabe: uno que se rechaza no gasta el tope. */
    public static function allow(string $key, int $max, int $seconds = 86400, int $amount = 1): bool
    {
        $key = 'igr-cases:'.$key;
        if ((int) RateLimiter::attempts($key) + $amount > $max) {
            return false;
        }
        RateLimiter::increment($key, $seconds, $amount);

        return true;
    }

    /** Los segundos que faltan para que quepa otro (0.94.0); null si cabe. No cuenta nada. */
    public static function wait(string $key, int $max): ?int
    {
        $key = 'igr-cases:'.$key;

        return (int) RateLimiter::attempts($key) < $max ? null : RateLimiter::availableIn($key);
    }

    /** true si esa red pasó el límite de este minuto (y cuenta el intento). */
    public static function tooMany(Request $request, string $bucket, int $perMinute): bool
    {
        return ! self::allow('minute:'.$bucket.':'.ClientIp::key($request), $perMinute, 60);
    }

    public static function max(string $name): int
    {
        return max(1, (int) config('igr-public.cases.'.$name));
    }
}
