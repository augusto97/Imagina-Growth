<?php

namespace App\Providers;

use App\Domain\Workspaces\Models\User;
use App\Support\Queue\FairRedisConnector;
use App\Support\Queue\HorizonFastStop;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    #[\Override]
    public function register(): void
    {
        parent::register();

        // Las colas con reparto justo entre negocios (0.72.0): driver `redis-fair` de config/queue.php.
        $this->callAfterResolving(QueueManager::class, function (QueueManager $manager): void {
            $manager->addConnector('redis-fair', fn () => new FairRedisConnector($this->app->make(Factory::class)));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        // Al reiniciar no espera a los trabajos en curso: terminan solos (0.84.0).
        HorizonFastStop::boot($this->app->make(Dispatcher::class));

        // Horizon::routeSmsNotificationsTo('15556667777');
        // Horizon::routeMailNotificationsTo('example@example.com');
        // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
    }

    /**
     * Register the Horizon gate.
     *
     * This gate determines who can access Horizon in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function ($user = null) {
            // Solo el equipo de la plataforma (users.is_platform_admin) y, como en /api/platform, con la verificación
            // en dos pasos activa (S15): Horizon muestra los datos de cada trabajo y permite reintentarlos.
            if (! $user instanceof User || ! (bool) ($user->getAttributes()['is_platform_admin'] ?? false)) {
                return false;
            }

            // 0.67.0 (auditoría de seguridad A12): siempre, aunque la instalación no exija la 2FA en los negocios.
            return $user->hasTwoFactorEnabled();
        });
    }
}
