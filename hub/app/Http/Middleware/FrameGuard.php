<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Html\PanelCsp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Laravel\Horizon\Horizon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nadie puede mostrar el panel dentro de un iframe de otro sitio (clickjacking, docs/auditoria-2026-11.md S12), ni
 * cargar plugins (`object-src 'none'`) ni cambiar la base de los enlaces relativos con un `<base>` inyectado
 * (`base-uri 'self'`). Desde 0.67.0 (seguridad F24) también `script-src` (App\Support\Html\PanelCsp): ningún guion en
 * línea salvo los que llevan el nonce de esta petición, que Vite y Horizon ponen solos y app.blade.php a mano. Las
 * páginas que fijan su propia política (reservas, reseñas, NPS) la conservan. Una página de error con `app.debug`
 * (la de Laravel trae guiones en línea) queda con la política de antes.
 */
final class FrameGuard
{
    public const CSP = "object-src 'none'; base-uri 'self'; frame-ancestors 'self'";

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        if (class_exists(Horizon::class)) {
            Horizon::cspNonce($nonce);
        }

        $response = $next($request);
        if (! $response->headers->has('X-Frame-Options')) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        if (! $response->headers->has('Content-Security-Policy')) {
            $debugError = (bool) config('app.debug') && $response->getStatusCode() >= 500;
            $response->headers->set('Content-Security-Policy', $debugError ? self::CSP : PanelCsp::header($request, $nonce));
        }

        return $response;
    }
}
