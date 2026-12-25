<?php

declare(strict_types=1);

namespace App\Domain\Commerce;

use App\Domain\Commerce\Actions\SiteCouponIssuer;
use App\Domain\Commerce\Console\AbandonCartsCommand;
use App\Domain\Commerce\Console\FillMissingRatesCommand;
use App\Domain\Commerce\Console\FillSubscriptionsCommand;
use App\Domain\Commerce\Console\OrderActionsCommand;
use App\Domain\Commerce\Console\RecoverPaidOrdersCommand;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Feed\Console\RefreshProductsCommand;
use App\Domain\Commerce\Jobs\ChangeCurrency;
use App\Domain\Commerce\Listeners\ClosePrepayOnPaid;
use App\Domain\Commerce\Listeners\OrderActionReply;
use App\Domain\Commerce\Listeners\ProjectShipments;
use App\Domain\Commerce\Watches\OrderNotShipped;
use App\Domain\Commerce\Watches\SubscriptionRenews;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Workspaces\Events\WorkspaceCurrencyChanged;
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
        $this->app->tag([OrderNotShipped::class, SubscriptionRenews::class], WatchedMoment::TAG); // «Cuando algo no pasa» (0.93.0)
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([AbandonCartsCommand::class, FillMissingRatesCommand::class, OrderActionsCommand::class, RecoverPaidOrdersCommand::class, FillSubscriptionsCommand::class]);
        }
        // Los productos que salen del archivo de la tienda (0.95.0).
        if ($this->app->runningInConsole()) {
            $this->commands([RefreshProductsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('igr:products:refresh')->everyTenMinutes()->withoutOverlapping()->onOneServer());

        Event::listen(InboundMessageReceived::class, OrderActionReply::class);
        Event::listen(EventIngested::class, ClosePrepayOnPaid::class);
        Event::listen(EventIngested::class, ProjectShipments::class);
        Event::listen(WorkspaceCurrencyChanged::class, fn (WorkspaceCurrencyChanged $e) => ChangeCurrency::dispatch($e->workspace->id));
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:carts:abandon')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:orders:actions')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // Pedidos y carritos en otra moneda que esperaban una tasa: después de igr:fx:update (01:17 y 13:17).
            $schedule->command('igr:fx:fill-missing')->dailyAt('01:37')->withoutOverlapping()->onOneServer();
            // Una sola vez por espacio de trabajo, la primera hora después de actualizar a la 0.75.0.
            $schedule->command('igr:orders:recover-paid --pending')->hourlyAt(23)->withoutOverlapping()->onOneServer();
            // Lo mismo con las suscripciones que ya habían llegado, después de actualizar a la 0.93.0.
            $schedule->command('igr:subscriptions:fill --pending')->hourlyAt(47)->withoutOverlapping()->onOneServer();
        });
    }
}
