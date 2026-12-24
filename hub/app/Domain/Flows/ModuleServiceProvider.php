<?php

declare(strict_types=1);

namespace App\Domain\Flows;

use App\Domain\Flows\Brief\FlowBriefSource;
use App\Domain\Flows\Console\DateTriggersCommand;
use App\Domain\Flows\Console\FlowHealthCommand;
use App\Domain\Flows\Console\SuggestFlowChangesCommand;
use App\Domain\Flows\Console\TickFlowsCommand;
use App\Domain\Flows\Console\WaitingFlowsCommand;
use App\Domain\Flows\Jobs\ActivateWaitingFlowsJob;
use App\Domain\Flows\Jobs\WarnTemplateDownJob;
use App\Domain\Flows\Listeners\RouteFlowTriggers;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Messaging\Models\WaTemplate;
use App\Ingest\Events\EventIngested;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Automatizaciones (modulos.md M09, hub/CLAUDE.md §7): TriggerRouter sobre la
 * ingesta, el scheduler de cada minuto y los disparadores por fecha cada hora. Las automatizaciones que esperan que
 * Meta apruebe sus textos de WhatsApp se revisan cuando cambia el estado de una plantilla y, de respaldo, cada hora. Si Meta
 * pausa o rechaza la de una activa, se avisa a dueños y administradores (0.84.0). Una vez al día se revisa si alguna dejó de
 * enviar (0.89.0, `Health\ReviewFlowHealth`) y cómo van las mejoras: una propuesta por semana (`Suggestions\ReviewSuggestions`).
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([FlowBriefSource::class], BriefSource::TAG); // «Para hoy» (0.89.0)
    }

    public function boot(): void
    {
        Event::listen(EventIngested::class, RouteFlowTriggers::class);
        WaTemplate::updated(function (WaTemplate $template): void {
            if ($template->wasChanged('status')) {
                ActivateWaitingFlowsJob::dispatchIfWaiting($template->workspace_id);
                WarnTemplateDownJob::dispatchIfDown($template);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([TickFlowsCommand::class, DateTriggersCommand::class, WaitingFlowsCommand::class]);
            $this->commands([FlowHealthCommand::class, SuggestFlowChangesCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:flows:tick')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:flows:date-triggers')->hourlyAt(5)->withoutOverlapping()->onOneServer();
            $schedule->command('igr:flows:waiting')->hourlyAt(35)->withoutOverlapping()->onOneServer();
            // Antes del aviso de la mañana: 5:20 a. m. en Bogotá.
            $schedule->command('igr:flows:health')->dailyAt('10:20')->withoutOverlapping()->onOneServer();
            $schedule->command('igr:flows:suggest')->dailyAt('10:50')->withoutOverlapping()->onOneServer();
        });
    }
}
