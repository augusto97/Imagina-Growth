<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Net\PublicLimit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un techo por red para todo lo de `/p/*` (0.67.0, auditoría B19), antes de buscar el sitio: una clave pública inventada,
 * un Origin falso o un widget que no existe también cuentan. Es alto (`igr-public.per_network_per_minute`), por encima de
 * los topes de cada ruta, porque con CGNAT muchas personas comparten una IPv4; lo registra
 * `SecurityPublicServiceProvider` como middleware global y solo mira las rutas públicas de los sitios.
 */
final class GuardPublicTraffic
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! str_starts_with($request->path(), 'p/') || $request->isMethod('OPTIONS')) {
            return $next($request);
        }
        $wait = PublicLimit::attempt([[PublicLimit::network('all', $request), (int) config('igr-public.per_network_per_minute', 3000), 60]]);

        return $wait !== null ? PublicLimit::response($wait, [], ['Cache-Control' => 'private, no-store']) : $next($request);
    }
}
