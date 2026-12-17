<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Net\ClientIp;
use App\Support\Net\PublicLimit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;

/**
 * El middleware `throttle` del hub (0.67.0, auditoría B5; lo registra `SecurityPublicServiceProvider`).
 *
 * `throttle:N,M` sin prefijo contaba por IP completa y con **un solo contador para todas las rutas**
 * (`sha1('|'.$ip)`): ver productos y reseñas gastaba el tope de escribir una reseña, y con IPv6 bastaba cambiar los
 * últimos bloques para esquivarlo. Aquí cada ruta tiene su contador, por la red de `ClientIp` (IPv4 tal cual, IPv6 por
 * su /64, en HMAC) o por la persona con sesión. Los limitadores con nombre (`throttle:login`) no cambian. El 429 trae
 * `Retry-After` y el mensaje en español neutro.
 */
final class ThrottleByNetwork extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        $scope = $route instanceof Route ? implode('|', $route->methods()).' '.$route->uri() : $request->path();
        $user = $request->user();
        $who = $user !== null ? 'u:'.$user->getAuthIdentifier() : ClientIp::key($request);

        return sha1($who.'|'.$scope);
    }

    /**
     * @param  Request  $request
     * @param  string  $key
     * @param  int  $maxAttempts
     * @param  callable|null  $responseCallback
     */
    protected function buildException($request, $key, $maxAttempts, $responseCallback = null)
    {
        $exception = parent::buildException($request, $key, $maxAttempts, $responseCallback);

        return $exception instanceof ThrottleRequestsException
            ? new ThrottleRequestsException(PublicLimit::message(), $exception->getPrevious(), $exception->getHeaders())
            : $exception;
    }
}
