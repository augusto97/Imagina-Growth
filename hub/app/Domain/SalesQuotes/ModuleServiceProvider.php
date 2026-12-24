<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes;

use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Payments\Events\PaymentLinkSettled;
use App\Domain\SalesQuotes\Console\SalesQuotesCommand;
use App\Domain\SalesQuotes\Events\QuoteMoved;
use App\Domain\SalesQuotes\Jobs\AcceptPaidQuote;
use App\Domain\SalesQuotes\Jobs\TidyQuoteCharges;
use App\Domain\SalesQuotes\Watches\QuoteUnanswered;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Las cotizaciones que hace el negocio (0.92.0, docs/diseno/venta-en-el-chat.md §2). `QuoteDesk` es la única que las cambia,
 * `Totals\QuoteTotals` la única que las suma y `QuoteCharge` la única que las cobra. Pagar una es aceptarla.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QuoteUnanswered::class], WatchedMoment::TAG); // «Cuando algo no pasa» (0.93.0)
    }

    public function boot(): void
    {
        Event::listen(PaymentLinkSettled::class, function (PaymentLinkSettled $event): void {
            if ($event->quoteFor !== null) {
                AcceptPaidQuote::dispatch($event->workspaceId, $event->linkId);
            }
        });
        // Un enlace para pagar lo que ya no se ofrece se cierra enseguida.
        Event::listen(QuoteMoved::class, function (QuoteMoved $event): void {
            if (in_array($event->kind, ['changed', 'accepted', 'declined', 'expired', 'cancelled'], true)) {
                TidyQuoteCharges::dispatch($event->workspaceId, $event->quoteId);
            }
        });
        if ($this->app->runningInConsole()) {
            $this->commands([SalesQuotesCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:sales-quotes:tick')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
