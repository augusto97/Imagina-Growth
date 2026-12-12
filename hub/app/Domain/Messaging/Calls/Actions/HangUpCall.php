<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallingFailed;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Calls\Support\CallUnavailable;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Support\Facades\Log;

/**
 * «Colgar» en la bandeja (0.35.0): solo quien la contestó. `terminate` a Meta y la llamada queda `completed` con la
 * duración que mide el hub; el `terminate` del webhook la corrige con la de Meta.
 */
final class HangUpCall
{
    public function __construct(
        private readonly MetaCalling $meta,
        private readonly CallLifecycle $lifecycle,
    ) {}

    /** @throws CallUnavailable */
    public function handle(Call $call, string $userId): Call
    {
        if ($call->status !== Call::ANSWERED) {
            throw new CallUnavailable('ended', __('La llamada ya terminó.'));
        }
        if ($call->answered_by !== $userId) {
            throw new CallUnavailable('not_yours', __('Esta llamada la contestó otra persona del equipo.'));
        }
        $account = ChannelAccount::query()->find($call->channel_account_id);
        if ($account !== null) {
            try {
                $this->meta->act($account, $call->provider_call_id, 'terminate');
            } catch (CallingFailed $e) {
                // Meta ya la cerró (el cliente colgó al mismo tiempo): aquí también termina.
                Log::warning('igr.calls.terminate_failed', ['call' => $call->id, 'code' => $e->metaCode]);
            }
        }
        $end = now();
        $this->lifecycle->finish($call, [Call::ANSWERED], Call::COMPLETED, [
            'end_reason' => 'agent', 'ended_at' => $end,
            'duration_seconds' => $call->answered_at !== null ? max(0, (int) $call->answered_at->diffInSeconds($end)) : null,
        ]);

        return $call->refresh();
    }
}
