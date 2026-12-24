<?php

declare(strict_types=1);

namespace App\Domain\Home;

use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\Sources\AgentSource;
use App\Domain\Home\Brief\Sources\InsightsSource;
use App\Domain\Home\Brief\Sources\MoneySource;
use App\Domain\Home\Brief\Sources\SetupSource;
use App\Domain\Home\Brief\Sources\StrategySource;
use App\Domain\Home\Console\DailySummaryCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Inicio (docs/diseno/enfoque-v3.md §4): programa el resumen de cada mañana (0.15.0) y registra las fuentes de «Para hoy» que son del
 * Inicio (0.89.0, docs/diseno/se-mantiene-solo.md §2.3); las demás las registra cada módulo.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SetupSource::class, MoneySource::class, AgentSource::class, InsightsSource::class, StrategySource::class], BriefSource::TAG);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DailySummaryCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Cada hora; a cada negocio le sale entre las 7:00 y las 11:00 de su zona, una vez al día por persona.
            $schedule->command('igr:home:daily-summary')->hourlyAt(9)->withoutOverlapping()->onOneServer();
        });
    }
}
