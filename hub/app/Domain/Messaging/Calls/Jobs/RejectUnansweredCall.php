<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Jobs;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Nadie contestó antes del tiempo (`ring_timeout_seconds`, 45 s; Meta corta entre 30 y 60 s, 0.35.0): el hub manda
 * `reject` y la llamada queda perdida (el chat espera a una persona). Nada si ya la contestaron o terminó.
 */
final class RejectUnansweredCall implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public string $workspaceIdValue, public string $callId)
    {
        $this->onQueue('messages:live');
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

    public function handle(CallLifecycle $lifecycle): void
    {
        $call = Call::query()->find($this->callId);
        if ($call === null || ! $call->isRinging()) {
            return;
        }
        $account = ChannelAccount::query()->find($call->channel_account_id);
        if ($account === null) {
            $lifecycle->finish($call, [Call::RINGING], Call::MISSED, ['end_reason' => 'timeout']);

            return;
        }
        $lifecycle->rejectByRule($account, $call, 'timeout');
    }
}
