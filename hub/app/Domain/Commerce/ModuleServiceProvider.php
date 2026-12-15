<?php

declare(strict_types=1);

namespace App\Domain\Commerce;

use App\Domain\Commerce\Actions\SiteCouponIssuer;
use App\Domain\Commerce\Console\AbandonCartsCommand;
use App\Domain\Commerce\Console\OrderActionsCommand;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Listeners\ClosePrepayOnPaid;
use App\Domain\Commerce\Listeners\OrderActionReply;
use App\Domain\Commerce\Listeners\ProjectShipments;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Ingest\Events\EventIngested;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Comercio: carritos, cupones y pedidos desde el chat (hub/CLAUDE.md §5 y §8). */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CouponIssuer::class, SiteCouponIssuer::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([AbandonCartsCommand::class, OrderActionsCommand::class]);
        }
        Event::listen(InboundMessageReceived::class, OrderActionReply::class);
        Event::listen(EventIngested::class, ClosePrepayOnPaid::class);
        Event::listen(EventIngested::class, ProjectShipments::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:carts:abandon')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:orders:actions')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
