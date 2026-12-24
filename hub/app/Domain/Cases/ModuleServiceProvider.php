<?php

declare(strict_types=1);

namespace App\Domain\Cases;

use App\Domain\Cases\Console\CasesCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Los casos: peticiones, quejas y reclamos con número y fecha límite (0.91.0, docs/diseno/casos-pqr-ayuda.md). `CaseDesk` es la única que los
 * cambia, `CaseMessenger` la única que le escribe al cliente sobre ellos y `Support\CaseDeadline` la única que cuenta su plazo.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CasesCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:cases:tick')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
