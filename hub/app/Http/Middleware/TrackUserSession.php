<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Platform\Support\Impersonations;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\UserSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sesiones activas (0.34.0, A14, modulos.md M01): en cada petición de la API con sesión (la SPA) anota la sesión de la
 * persona y, si la cerraron desde otro equipo, la cierra aquí y responde 401 (`reason: session_revoked`). Las peticiones con un
 * token de la API pública no tienen sesión y pasan sin tocar nada.
 */
final class TrackUserSession
{
    public function __construct(private readonly UserSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->session()->isStarted()) {
            return $next($request);
        }
        $user = Auth::guard('web')->user();
        if (! $user instanceof User) {
            return $next($request);
        }
        // 0.68.0: como otra persona («Entrar como esta persona»), la sesión sigue siendo de quien entró: se anota y se
        // cierra con las suyas, y la persona no ve una sesión que no abrió.
        $by = Impersonations::impersonatorIdFrom($request);
        if ($by !== null) {
            $impersonator = User::query()->find($by);
            if ($impersonator instanceof User) {
                $user = $impersonator;
            }
        }
        if (! $this->sessions->track($request, $user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                // `unauthenticated`: la SPA lleva al ingreso como con cualquier sesión vencida.
                'error' => 'unauthenticated',
                'reason' => 'session_revoked',
                'message' => __('Cerraron esta sesión desde otro equipo. Vuelve a iniciar sesión.'),
            ], 401);
        }

        return $next($request);
    }
}
