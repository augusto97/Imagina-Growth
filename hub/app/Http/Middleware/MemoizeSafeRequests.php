<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Cache\RequestMemo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enciende `RequestMemo` solo en las peticiones de lectura (GET y HEAD) de la API y la apaga y vacía al terminar, pase lo
 * que pase: lo memorizado nunca llega a otra petición ni a una que escribe.
 */
final class MemoizeSafeRequests
{
    public function __construct(private readonly RequestMemo $memo) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            return $next($request);
        }
        $this->memo->enable();
        try {
            return $next($request);
        } finally {
            $this->memo->disable();
        }
    }
}
