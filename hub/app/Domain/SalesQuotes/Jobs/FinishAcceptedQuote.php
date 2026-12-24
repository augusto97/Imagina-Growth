<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Jobs;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Notices\QuoteCopy;
use App\Domain\SalesQuotes\Support\QuoteLead;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Lo que sigue a una aceptación (0.92.0): el lead toma su valor y al cliente le llega su copia. Repetirlo no cambia nada. */
final class FinishAcceptedQuote implements ShouldQueue, WorkspaceAware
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

    public function handle(CurrentWorkspace $current, QuoteCopy $copy): void
    {
        $quote = SalesQuote::query()->find($this->quoteId);
        if ($quote === null) {
            return;
        }
        $copy->accepted($current->get(), $quote);
        QuoteLead::accepted($current->get(), $quote);
    }
}
