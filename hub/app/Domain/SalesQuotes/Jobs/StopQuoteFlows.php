<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Jobs;

use App\Domain\Flows\Support\TriggerQuote;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** La cotización dejó de esperar respuesta (0.92.0): terminan sus automatizaciones que esperaban, y si la aceptó, cumplieron su meta. */
final class StopQuoteFlows implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que las termina. Una renovada o cambiada sigue esperando respuesta. */
    public const KINDS = ['accepted', 'declined', 'cancelled', 'expired'];

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public string $workspaceIdValue, public string $quoteId, public string $kind)
    {
        $this->onQueue('triggers');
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

    public function handle(CurrentWorkspace $current): void
    {
        $quote = SalesQuote::query()->find($this->quoteId);
        // Entre que pasó y ahora la pudieron renovar: entonces sigue esperando respuesta.
        if ($quote !== null && ! $quote->waiting()) {
            TriggerQuote::moved($current->get(), $quote, 'quote.'.$this->kind);
        }
    }
}
