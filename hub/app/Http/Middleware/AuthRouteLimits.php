<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\AccountSecurity;
use App\Providers\SecurityAuthServiceProvider;
use App\Support\Auth\FailedAttempt;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Topes de las rutas de Fortify que no traen el suyo (0.67.0, auditoría de seguridad A3, A5, A6 y B12). Fortify no deja
 * poner middleware por ruta, así que este va en su grupo (`config/fortify.php` `middleware`) y elige el limitador con
 * nombre de `SecurityAuthServiceProvider` por el nombre de la ruta. Así sigue sirviendo con `route:cache`.
 *
 * En las rutas que revisan la contraseña con sesión, cada contraseña actual equivocada (`wrongPassword`) cuenta para
 * `AccountSecurity::passwordCheckFailed` (al décimo fallo en una hora, la sesión se cierra y llega un aviso).
 */
final class AuthRouteLimits
{
    /** Ruta de Fortify → limitador con nombre. */
    public const LIMITERS = [
        'password.confirm.store' => SecurityAuthServiceProvider::PASSWORD_CHECK,
        'user-password.update' => SecurityAuthServiceProvider::PASSWORD_CHECK,
        'user-profile-information.update' => SecurityAuthServiceProvider::PASSWORD_CHECK,
        'password.email' => SecurityAuthServiceProvider::PASSWORD_FORGOT,
        'password.update' => SecurityAuthServiceProvider::PASSWORD_RESET,
        'register.store' => SecurityAuthServiceProvider::REGISTER,
    ];

    public function __construct(private readonly ThrottleRequests $throttle, private readonly AccountSecurity $security) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limiter = self::LIMITERS[(string) $request->route()?->getName()] ?? null;
        if ($limiter === null) {
            return $next($request);
        }
        $user = $request->user();
        $response = $this->throttle->handle($request, $next, $limiter);
        if ($limiter === SecurityAuthServiceProvider::PASSWORD_CHECK && $user instanceof User && self::wrongPassword($request, $response)) {
            $this->security->passwordCheckFailed($user, $request);
        }

        return $response;
    }

    /**
     * ¿La respuesta dice que la contraseña actual no es la correcta? Solo eso cuenta como fallo: una contraseña nueva que
     * no cumple las reglas no. Vale para la SPA (JSON) y para un formulario (redirección), como en `FailedAttempt`.
     */
    public static function wrongPassword(Request $request, Response $response): bool
    {
        return FailedAttempt::is($request, $response, $request->route()?->getName() === 'password.confirm.store' ? 'password' : 'current_password');
    }
}
