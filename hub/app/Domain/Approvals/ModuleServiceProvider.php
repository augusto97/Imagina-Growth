<?php

declare(strict_types=1);

namespace App\Domain\Approvals;

use App\Domain\Approvals\Console\ApprovalsTickCommand;
use App\Domain\Approvals\Listeners\WatchCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Que el cliente apruebe una campaña con un enlace (0.94.0, docs/diseno/para-la-agencia.md §3). `ApprovalGate` es la única que decide si una
 * campaña puede salir, `Facts\CampaignFacts` la única que dice si es la misma que se aprobó y `Facts\SeenWords` la única que lo cuenta.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ApprovalsTickCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:approvals:tick')->everyMinute()->withoutOverlapping()->onOneServer();
        });
        // Cambió lo que alguien ya vio o aprobó.
        Event::listen('eloquent.updated: '.Campaign::class, [WatchCampaign::class, 'campaign']);
        Event::listen('eloquent.updated: '.Template::class, [WatchCampaign::class, 'message']);
        Event::listen('eloquent.updated: '.Segment::class, [WatchCampaign::class, 'segment']);
        Event::listen('eloquent.deleted: '.Segment::class, [WatchCampaign::class, 'segment']);
    }
}
