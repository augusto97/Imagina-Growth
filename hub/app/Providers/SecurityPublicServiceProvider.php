<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\GuardPublicTraffic;
use App\Http\Middleware\ThrottleByNetwork;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Support\ServiceProvider;

/**
 * Lo público (0.67.0, auditoría de seguridad B, frente B): `throttle` cuenta por ruta y por red (`ThrottleByNetwork`, B5)
 * y `/p/*` tiene un techo por red antes de buscar el sitio (`GuardPublicTraffic`, B19). Los topes de cada ruta pública
 * están en `config/igr-public.php`.
 *
 * El kernel HTTP puede existir antes de que arranquen los proveedores (una petición lo crea primero) o después (las
 * pruebas y la consola): en los dos casos se le cambia el alias y se le agrega el middleware una sola vez.
 */
final class SecurityPublicServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->resolved(HttpKernelContract::class)) {
            self::configure($this->app->make(HttpKernelContract::class));
        } else {
            $this->app->afterResolving(HttpKernelContract::class, fn (HttpKernelContract $kernel) => self::configure($kernel));
        }
    }

    private static function configure(HttpKernelContract $kernel): void
    {
        if (! $kernel instanceof HttpKernel) {
            return;
        }
        $aliases = $kernel->getMiddlewareAliases();
        if (($aliases['throttle'] ?? null) !== ThrottleByNetwork::class) {
            $kernel->setMiddlewareAliases(['throttle' => ThrottleByNetwork::class] + $aliases);
        }
        if (! $kernel->hasMiddleware(GuardPublicTraffic::class)) {
            $kernel->pushMiddleware(GuardPublicTraffic::class);
        }
    }
}
