<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Jobs;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** La cotización cambió, se retiró, venció o le dijeron que no (0.92.0): cierra los enlaces de pago que ya no son lo que se ofrece. */
final class TidyQuoteCharges implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [5, 20, 60, 180];

    public function __construct(public string $workspaceIdValue, public string $quoteId)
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

    public function handle(): void
    {
        $quote = SalesQuote::query()->with('items')->find($this->quoteId);
        if ($quote !== null) {
            QuoteCharge::tidy($quote);
        }
    }
}
