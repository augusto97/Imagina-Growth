<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes;

use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Payments\Events\PaymentLinkSettled;
use App\Domain\SalesQuotes\Chat\QuoteButtonReply;
use App\Domain\SalesQuotes\Chat\QuoteRunner;
use App\Domain\SalesQuotes\Console\SalesQuotesCommand;
use App\Domain\SalesQuotes\Events\QuoteMoved;
use App\Domain\SalesQuotes\Jobs\AcceptPaidQuote;
use App\Domain\SalesQuotes\Jobs\FinishAcceptedQuote;
use App\Domain\SalesQuotes\Jobs\StopQuoteFlows;
use App\Domain\SalesQuotes\Jobs\TellQuoteTeam;
use App\Domain\SalesQuotes\Jobs\TidyQuoteCharges;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteChatRefresh;
use App\Domain\SalesQuotes\Watches\QuoteUnanswered;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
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
        // Lo que manda el agente cuando la aprueba el equipo o la confirma el cliente (0.92.0).
        $this->app->tag([QuoteRunner::class], ActionRunner::TAG);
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
        // La franja de su chat se mueve sola y, si salió, nadie tiene que aprobarla otra vez.
        Event::listen(QuoteMoved::class, function (QuoteMoved $event): void {
            $ws = Workspace::query()->find($event->workspaceId);
            if ($ws !== null) {
                app(CurrentWorkspace::class)->run($ws, function () use ($event): void {
                    $quote = SalesQuote::query()->find($event->quoteId);
                    if ($quote !== null && $event->kind === 'sent') {
                        rescue(fn () => QuoteRunner::handled($quote));
                    }
                    if ($quote !== null) {
                        rescue(fn () => QuoteChatRefresh::now($quote));
                    }
                });
            }
        });
        // Lo que ve el cliente y lo que se le cuenta al equipo (0.92.0).
        Event::listen(QuoteMoved::class, function (QuoteMoved $event): void {
            if ($event->kind === 'accepted') {
                FinishAcceptedQuote::dispatch($event->workspaceId, $event->quoteId);
            }
            if (in_array($event->kind, StopQuoteFlows::KINDS, true)) {
                StopQuoteFlows::dispatch($event->workspaceId, $event->quoteId, $event->kind);
            }
            if ($event->tell && in_array($event->kind, TellQuoteTeam::KINDS, true)) {
                TellQuoteTeam::dispatch($event->workspaceId, $event->quoteId, $event->kind, $event->userId);
            }
        });
        // «Quiero seguir», «Mantenerla» y «Por ahora no» de los recordatorios (0.92.0).
        Event::listen(InboundMessageReceived::class, QuoteButtonReply::class);
        if ($this->app->runningInConsole()) {
            $this->commands([SalesQuotesCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:sales-quotes:tick')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        });
    }
}
