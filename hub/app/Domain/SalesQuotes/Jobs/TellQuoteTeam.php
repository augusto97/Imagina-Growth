<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Jobs;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Notices\QuoteTeamNotice;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Le cuenta al equipo lo que pasó con una cotización (0.92.0, `QuoteTeamNotice`). Repetirlo no avisa dos veces. */
final class TellQuoteTeam implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que se avisa. Lo demás queda en su historia. */
    public const KINDS = ['viewed', 'accepted', 'declined', 'expiring', 'asked', 'paid_anyway'];

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public string $workspaceIdValue, public string $quoteId, public string $kind, public ?string $userId = null)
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

    public function handle(CurrentWorkspace $current): void
    {
        $quote = SalesQuote::query()->find($this->quoteId);
        $kind = $quote !== null && $this->kind === 'asked' ? QuoteTeamNotice::asked($quote) : $this->kind;
        if ($quote !== null && $kind !== null && self::holds($quote, $kind)) {
            QuoteTeamNotice::moved($current->get(), $quote, $kind, $this->userId);
        }
    }

    /** ¿Sigue siendo cierto? Entre que pasó y ahora la pudo aceptar, o el negocio la pudo renovar. */
    private static function holds(SalesQuote $quote, string $kind): bool
    {
        return match ($kind) {
            'accepted' => $quote->status === 'accepted',
            'declined' => $quote->status === 'declined',
            'viewed', 'expiring' => $quote->waiting(),
            'renew' => ! $quote->waiting() && ! $quote->locked(),
            default => $quote->status !== 'accepted',
        };
    }
}
