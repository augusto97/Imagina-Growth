<?php

declare(strict_types=1);

namespace App\Domain\AgentApps;

use App\Domain\AgentApps\Console\CheckAgentAppsCommand;
use App\Domain\AgentApps\Runners\McpRunner;
use App\Domain\AgentApps\Support\AppLimits;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Conectar otra app con un enlace (0.90.0, docs/diseno/conexiones-abiertas.md §4): sus herramientas son acciones del agente (`type = mcp`). Las
 * pruebas usan `Testing\FakeMcpServer`.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([McpRunner::class], ActionRunner::TAG);
    }

    public function boot(): void
    {
        AgentAction::saving(AppLimits::guard(...));
        AgentAction::saved(AppLimits::settle(...));
        if ($this->app->runningInConsole()) {
            $this->commands([CheckAgentAppsCommand::class]);
        }
        // A cada una le toca cuando dice `next_check_at`; esto solo mira a cuáles.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:agent:apps-check')->everyTenMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
