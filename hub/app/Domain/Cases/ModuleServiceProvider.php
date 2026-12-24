<?php

declare(strict_types=1);

namespace App\Domain\Cases;

use App\Domain\Cases\Console\CasesCommand;
use App\Domain\Cases\Console\CaseUploadsCommand;
use App\Domain\Cases\Listeners\CaseClaimInbound;
use App\Domain\Cases\Watches\CaseDueSoon;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Inbox\Events\InboundMessageReceived;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Los casos: peticiones, quejas y reclamos con número y fecha límite (0.91.0, docs/diseno/casos-pqr-ayuda.md). `CaseDesk` es la única que los
 * cambia, `CaseMessenger` la única que le escribe al cliente sobre ellos y `Support\CaseDeadline` la única que cuenta su plazo.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CaseDueSoon::class], WatchedMoment::TAG); // «Cuando algo no pasa» (0.93.0)
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CasesCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:cases:tick')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        });
        $this->publicPages();
    }

    /** Lo que ve el cliente: el formulario, la página del caso y «recibirlo por WhatsApp». */
    private function publicPages(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CaseUploadsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:cases:sweep-uploads')->hourlyAt(47)->withoutOverlapping()->onOneServer();
        });
        Event::listen(InboundMessageReceived::class, CaseClaimInbound::class);
    }
}
