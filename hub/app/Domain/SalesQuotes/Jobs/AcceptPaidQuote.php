<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Jobs;

use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Events\QuoteMoved;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Pagaron el anticipo, o todo, de una cotización que no habían aceptado (0.92.0): pagar es aceptar. Pasa cuando el cobro se manda por el
 * chat y la persona no abre la página. La que ya estaba aceptada no cambia. Una que se retiró, o que el negocio cambió mientras el pago venía
 * en camino, no queda aceptada sola: el pago cuenta igual y al equipo se le avisa una vez (`paid_anyway`).
 */
final class AcceptPaidQuote implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [5, 20, 60, 180];

    public function __construct(public string $workspaceIdValue, public string $linkId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(QuoteDesk $desk): void
    {
        $link = PaymentLink::query()->where('status', 'paid')->whereNotNull('sales_quote_id')->find($this->linkId);
        $quote = $link !== null ? SalesQuote::query()->find($link->sales_quote_id) : null;
        if ($link === null || $quote === null) {
            return;
        }
        if ($quote->status !== 'accepted') {
            try {
                $quote = $desk->accept($quote, QuoteAcceptance::payment($link->sales_quote_version));
            } catch (QuoteRefused) {
                // Una vez por pago: el reloj lo vuelve a mirar mientras siga sin aceptarse.
                if (Cache::add(RedisKey::for($link->workspace_id, 'sales_quote:paid_anyway:'.$link->id), 1, now()->addDays(60))) {
                    QuoteMoved::dispatch($link->workspace_id, $quote->id, 'paid_anyway', $quote->version);
                }

                return;
            }
        }
        QuoteCharge::tidy($quote); // otro enlace por el mismo anticipo ya no se paga
    }
}
