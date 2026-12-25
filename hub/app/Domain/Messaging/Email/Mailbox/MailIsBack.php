<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Volvió a llegar uno a una dirección que estaba callada (`MailSilence`): se quita el problema y se dice. En la cola, porque manda un correo. */
final class MailIsBack implements ShouldQueue, WorkspaceAware
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60];

    public function __construct(private readonly string $workspaceId, private readonly string $accountId)
    {
        $this->onQueue('triggers');
    }

    public function workspaceId(): string
    {
        return $this->workspaceId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ChannelHealth $health): void
    {
        $account = ChannelAccount::query()->find($this->accountId);
        if ($account !== null && $account->problem === ChannelFault::QUIET) {
            $health->recovered($account);
        }
    }
}
