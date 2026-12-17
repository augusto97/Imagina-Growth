<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Workspaces\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Solo el equipo de la plataforma (`users.is_platform_admin`), siempre con 2FA (0.67.0, A12). */
final class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // Un usuario recién creado en memoria puede no traer la columna: cuenta como «no».
        if (! $user instanceof User || ! (bool) ($user->getAttributes()['is_platform_admin'] ?? false)) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        // 0.67.0 (auditoría de seguridad A12): siempre con 2FA, aunque la instalación no la exija en los negocios. Una
        // contraseña filtrada de la plataforma no debe bastar para instalar versiones, cambiar copias o invitar.
        if (! $user->hasTwoFactorEnabled()) {
            return response()->json([
                'error' => 'two_factor_required',
                'message' => __('Activa la verificación en dos pasos para usar el panel de la plataforma.'),
            ], 403);
        }

        return $next($request);
    }
}
