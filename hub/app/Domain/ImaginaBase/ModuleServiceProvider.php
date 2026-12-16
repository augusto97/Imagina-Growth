<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase;

use App\Domain\ImaginaBase\Console\SyncBaseCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Imagina Base (0.64.0, modulos.md M19): clientes, leads y pedidos de Growth en listas de Base, ida y vuelta.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }
        $this->commands([SyncBaseCommand::class]);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:base:sync')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:base:sync --full')->dailyAt('04:17')->withoutOverlapping()->onOneServer();
        });
    }
}
