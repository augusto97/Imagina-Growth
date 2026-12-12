<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Jobs;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallingFailed;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Nadie contestó antes del tiempo (`ring_timeout_seconds`, 45 s; Meta corta entre 30 y 60 s, 0.35.0): el hub manda
 * `reject` y la llamada queda perdida (el chat espera a una persona). Nada si ya la contestaron o terminó.
 *
 * En una llamada que hizo el negocio (0.36.0, `outbound_timeout_seconds`): si Meta no avisó, el hub manda `terminate`
 * y queda `missed` con `unanswered`.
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

    public function handle(CallLifecycle $lifecycle, MetaCalling $meta): void
    {
        $call = Call::query()->find($this->callId);
        if ($call === null || ! $call->isRinging()) {
            return;
        }
        $account = ChannelAccount::query()->find($call->channel_account_id);
        if ($call->isOutbound()) {
            if ($account !== null) {
                try {
                    $meta->act($account, $call->provider_call_id, 'terminate');
                } catch (CallingFailed $e) {
                    Log::warning('igr.calls.terminate_failed', ['call' => $call->id, 'code' => $e->metaCode]);
                }
            }
            $lifecycle->finish($call, [Call::RINGING], Call::MISSED, ['end_reason' => 'unanswered']);

            return;
        }
        if ($account === null) {
            $lifecycle->finish($call, [Call::RINGING], Call::MISSED, ['end_reason' => 'timeout']);

            return;
        }
        $lifecycle->rejectByRule($account, $call, 'timeout');
    }
}
