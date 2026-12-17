<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Jobs;

use App\Domain\Messaging\Channels\Drivers\LinkedInPageDriver;
use App\Domain\Messaging\Comments\Actions\PollLinkedInComments;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Trae los comentarios nuevos de una página de LinkedIn (cola `default`, 0.66.0, `PollLinkedInComments`). Lo encola
 * `igr:linkedin:comments` cada 5 minutos; uno a la vez por página. Una falla pasajera de LinkedIn se reintenta.
 */
final class PollLinkedInCommentsJob implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public string $workspaceIdValue, public string $accountId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->accountId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 180];
    }

    public function handle(PollLinkedInComments $poll): void
    {
        $account = ChannelAccount::query()->where('provider', LinkedInPageDriver::PROVIDER)->find($this->accountId);
        if ($account === null || ! $account->isActive()) {
            return;
        }
        $poll->handle($account);
    }
}
