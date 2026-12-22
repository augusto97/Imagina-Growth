<?php

declare(strict_types=1);

namespace App\Domain\Measurement;

use App\Domain\Measurement\Audiences\AudiencesServiceProvider;
use App\Domain\Measurement\Console\AdChatArrivalsCommand;
use App\Domain\Measurement\Console\AttributionBackfillCommand;
use App\Domain\Measurement\Console\ImportAdSpendCommand;
use App\Domain\Measurement\Listeners\AttributionListener;
use App\Domain\Measurement\Listeners\ConversionRouter;
use App\Domain\Measurement\Listeners\ReportChatLead;
use App\Ingest\Events\EventIngested;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Medición (M06): conversiones desde el servidor, atribución de canales y gasto en anuncios. */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Audiencias (Fase 3): su propio proveedor dentro de Medición.
        $this->app->register(AudiencesServiceProvider::class);
    }

    public function boot(): void
    {
        Event::listen(EventIngested::class, ConversionRouter::class);
        Event::listen(EventIngested::class, AttributionListener::class);
        Event::listen(EventIngested::class, ReportChatLead::class);

        if ($this->app->runningInConsole()) {
            $this->commands([AdChatArrivalsCommand::class, AttributionBackfillCommand::class, ImportAdSpendCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Gasto: las plataformas cierran el día con retraso y ajustan cifras; se reimportan 3 días.
            $schedule->command('igr:ad-spend:import --days=3')->dailyAt('05:17')->withoutOverlapping()->onOneServer();
            // Las cuentas que aún no piden su historia de 90 días (las de antes de la 0.75.0, una vez al actualizar).
            $schedule->command('igr:ad-spend:import --pending')->hourlyAt(23)->withoutOverlapping()->onOneServer();
            // Pedidos importados o que llegaron sin atribución.
            $schedule->command('igr:attribution:backfill')->dailyAt('04:23')->withoutOverlapping()->onOneServer();
            // Los chats de anuncios de antes de la 0.29.0: una vez por espacio de trabajo, la primera noche.
            $schedule->command('igr:ads:chat-arrivals --pending')->dailyAt('04:41')->withoutOverlapping()->onOneServer();
        });
    }
}
