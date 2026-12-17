<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Support\HealthAccess;
use App\Support\Net\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Límites de tasa del servidor y del borde (0.67.0, auditoría F: servidor, Redis, Caddy y DDoS).
 *
 * - `health`: /health y /health/ready en público, por IP (red /64 en IPv6, ClientIp::key). Desde la propia máquina o
 *   con el token de salud no hay tope (el actualizador y los monitores con token), F15/B20.
 */
final class SecurityInfraServiceProvider extends ServiceProvider
{
    public const HEALTH_LIMITER = 'health';

    public function boot(): void
    {
        RateLimiter::for(self::HEALTH_LIMITER, function (Request $request): Limit {
            if (HealthAccess::detailed($request)) {
                return Limit::none();
            }

            return Limit::perMinute(max(1, (int) config('igr.health.public_per_minute', 60)))
                ->by('health:'.ClientIp::key($request))
                ->response(static fn (Request $request, array $headers) => response()->json(
                    ['message' => __('Demasiadas consultas. Espera un momento y vuelve a intentarlo.')],
                    429,
                    $headers,
                ));
        });
    }
}
