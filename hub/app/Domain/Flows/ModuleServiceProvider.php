<?php

declare(strict_types=1);

namespace App\Domain\Flows;

use App\Domain\Flows\Brief\FlowBriefSource;
use App\Domain\Flows\Console\DateTriggersCommand;
use App\Domain\Flows\Console\FlowHealthCommand;
use App\Domain\Flows\Console\SuggestFlowChangesCommand;
use App\Domain\Flows\Console\TickFlowsCommand;
use App\Domain\Flows\Console\WaitingFlowsCommand;
use App\Domain\Flows\Console\WatchFlowsCommand;
use App\Domain\Flows\Jobs\ActivateWaitingFlowsJob;
use App\Domain\Flows\Jobs\WarnTemplateDownJob;
use App\Domain\Flows\Listeners\RouteFlowTriggers;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Says\EnterBySaying;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchList;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Inbox\Says\Events\SaysRead;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Inbox\Says\PhraseUser;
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
 * enviar (0.89.0, `Health\ReviewFlowHealth`) y cómo van las mejoras: una propuesta por semana (`Suggestions\ReviewSuggestions`). Cada
 * minuto, lo que empieza «Cuando algo no pasa» (0.93.0, `Watches\ReviewWatches`).
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([FlowBriefSource::class], BriefSource::TAG); // «Para hoy» (0.89.0)
        $this->app->singleton(WatchedMoments::class); // «Cuando algo no pasa» (0.93.0): cada módulo registra los suyos
        $this->app->tag([FlowPhrases::class], PhraseUser::TAG); // «Si el cliente dice…» (0.93.0): las ideas de las encendidas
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

        // «Cuando algo no pasa» (0.93.0): encender, pausar o cambiar la automatización deja al día lo que se revisa cada minuto.
        Flow::saved(function (Flow $flow): void {
            if ($flow->wasRecentlyCreated || $flow->wasChanged(['status', 'trigger'])) {
                WatchList::sync($flow);
            }
        });
        Flow::deleted(fn (Flow $flow) => WatchList::forget($flow));

        // «Si el cliente dice…» (0.93.0): qué ideas están en uso cambia al encender, pausar, publicar o borrar.
        Event::listen(SaysRead::class, EnterBySaying::class);
        Flow::saved(function (Flow $flow): void {
            if ($flow->wasRecentlyCreated || $flow->wasChanged(['status', 'trigger', 'current_version_id'])) {
                $this->app->make(PhraseList::class)->sync($flow->workspace_id);
            }
        });
        Flow::deleted(fn (Flow $flow) => $this->app->make(PhraseList::class)->sync($flow->workspace_id));

        if ($this->app->runningInConsole()) {
            $this->commands([TickFlowsCommand::class, DateTriggersCommand::class, WaitingFlowsCommand::class]);
            $this->commands([FlowHealthCommand::class, SuggestFlowChangesCommand::class, WatchFlowsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:flows:tick')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:flows:watch')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:flows:date-triggers')->hourlyAt(5)->withoutOverlapping()->onOneServer();
            $schedule->command('igr:flows:waiting')->hourlyAt(35)->withoutOverlapping()->onOneServer();
            // Antes del aviso de la mañana: 5:20 a. m. en Bogotá.
            $schedule->command('igr:flows:health')->dailyAt('10:20')->withoutOverlapping()->onOneServer();
            $schedule->command('igr:flows:suggest')->dailyAt('10:50')->withoutOverlapping()->onOneServer();
        });
    }
}
