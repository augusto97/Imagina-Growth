<?php

declare(strict_types=1);

namespace App\Domain\Workspaces;

use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Support\DefaultBranding;
use App\Domain\Workspaces\Support\UserSessions;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Contratos por defecto de cuentas y espacios de trabajo (la agencia reemplaza la marca, M22) y las sesiones activas. */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bindIf(Branding::class, DefaultBranding::class);
    }

    public function boot(): void
    {
        // Sesiones activas (0.34.0, A14): al cerrar sesión, la fila de este equipo ya no hace falta.
        Event::listen(Logout::class, function (): void {
            $request = request();
            if ($request->hasSession()) {
                app(UserSessions::class)->forgetCurrent($request);
            }
        });
    }
}
