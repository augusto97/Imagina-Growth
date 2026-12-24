<?php

declare(strict_types=1);

namespace App\Domain\Sites;

use App\Domain\Sites\Console\PurgeHeldBatchesCommand;
use App\Domain\Sites\Console\PushSiteConfigCommand;
use App\Domain\Sites\Console\ReviewWebLinesCommand;
use App\Domain\Sites\Console\SettleAddressesCommand;
use App\Domain\Sites\Console\SiteHealthCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Sitios conectados: el semáforo de salud cada 10 minutos (docs/auditoria-2026-11.md F6) y, cada dos, el aviso a las
 * tiendas cuyos ajustes cambiaron (0.78.0). Cada diez minutos sigue en su dirección nueva a la que se mudó y nadie ha respondido,
 * si es seguro, y cada noche vence lo que llegó desde otra dirección sin respuesta (0.84.0).
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }
        $this->commands([SiteHealthCommand::class, PushSiteConfigCommand::class, PurgeHeldBatchesCommand::class, SettleAddressesCommand::class]);
        $this->commands([ReviewWebLinesCommand::class]);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:sites:health')->everyTenMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:sites:settle-addresses')->everyTenMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:sites:push-config')->everyTwoMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:sites:purge-held')->dailyAt('08:20')->withoutOverlapping()->onOneServer(); // 3:20 a. m. en Bogotá
            // Las webs con la línea de código (0.95.0): cada una, una vez al día y a su hora.
            $schedule->command('igr:sites:web-line')->everyTenMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
