<?php

declare(strict_types=1);

namespace App\Domain\Sheets;

use App\Domain\Sheets\Console\WriteSheetsCommand;
use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Sheets\Google\GoogleSheetsApi;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Hojas de cálculo de Google (0.90.0, docs/diseno/conexiones-abiertas.md §2). Las pruebas usan `FakeSheets::install()`.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SheetsApi::class, GoogleSheetsApi::class);
    }

    public function boot(): void
    {
        // «Guardar en una hoja»: lo que cambia en la app va a la cola de cada hoja, y cada minuto se escribe lo pendiente.
        ExportEvents::listen();
        if ($this->app->runningInConsole()) {
            $this->commands([WriteSheetsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:sheets:write')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:sheets:write --sweep')->dailyAt('04:37')->onOneServer();
        });
    }
}
