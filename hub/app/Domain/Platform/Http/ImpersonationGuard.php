<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Platform\Support\CurrentImpersonation;
use App\Domain\Platform\Support\Impersonations;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Entrar como esta persona» (0.68.0) en cada petición con sesión de la API y de `/auth`: si la sesión va como otra
 * persona, revisa que la entrada siga abierta (`Impersonations::resolve`; si no, la sesión vuelve a quien entró y
 * responde 401 con `reason: impersonation_ended`, que la SPA lleva de vuelta a Plataforma), frena lo que no se hace
 * como otra persona (`Impersonations::blocked`, 403 `impersonation_blocked`) y, al cerrar sesión, cierra la entrada antes
 * de que Fortify cierre la sesión. Va antes de `TrackUserSession`.
 */
final class ImpersonationGuard
{
    public function __construct(
        private readonly Impersonations $impersonations,
        private readonly CurrentImpersonation $current,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Cada petición empieza sin entrada: nada de una petición anterior del mismo proceso.
        $this->current->clear();
        if (! $request->hasSession() || ! $request->session()->isStarted() || ! $request->session()->has(Impersonations::SESSION_KEY)) {
            return $next($request);
        }
        if (! $this->impersonations->resolve($request)) {
            return response()->json([
                'error' => 'unauthenticated',
                'reason' => 'impersonation_ended',
                'message' => __('La entrada como esta persona terminó. Volviste a tu cuenta.'),
            ], 401);
        }
        if ($request->is('auth/logout')) {
            $this->impersonations->logout($request);

            return $next($request);
        }
        if (Impersonations::blocked($request)) {
            return response()->json([
                'error' => 'impersonation_blocked',
                'message' => __('Mientras entras como otra persona no puedes cambiar su contraseña, su correo, su verificación ni sus sesiones, ni crear negocios o accesos nuevos, ni recibir sus notificaciones aquí. Vuelve a tu cuenta para hacerlo desde Plataforma.'),
            ], 403);
        }

        return $next($request);
    }
}
