<?php

declare(strict_types=1);

namespace App\Domain\Home;

use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\Fixes\AnswerFix;
use App\Domain\Home\Brief\Fixes\CampaignFix;
use App\Domain\Home\Brief\Fixes\FixHandler;
use App\Domain\Home\Brief\Fixes\FlowFix;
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
 * Inicio y sus arreglos (0.89.0, docs/diseno/se-mantiene-solo.md §2.3 y §2.4); las demás las registra cada módulo.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SetupSource::class, MoneySource::class, AgentSource::class, InsightsSource::class, StrategySource::class], BriefSource::TAG);
        $this->app->tag([CampaignFix::class, AnswerFix::class, FlowFix::class], FixHandler::TAG);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DailySummaryCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Cada hora; a cada persona le llega a la que eligió (de 6 a 11 de la mañana en la zona del negocio), una vez al día.
            $schedule->command('igr:home:daily-summary')->hourlyAt(9)->withoutOverlapping()->onOneServer();
        });
    }
}
