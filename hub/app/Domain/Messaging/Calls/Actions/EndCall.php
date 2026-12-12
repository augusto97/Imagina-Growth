<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Channels\Data\CallEvent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Terminó una llamada de WhatsApp (`terminate`, 0.35.0): una que sonaba queda `missed` (colgó el cliente o Meta la
 * cortó sin respuesta), una contestada `completed` con la duración de Meta (o `failed` si se cayó). Idempotente: si ya
 * terminó aquí (alguien colgó desde la bandeja o el hub la rechazó), solo completa la duración y la hora del final.
 */
final class EndCall
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly CallLifecycle $lifecycle,
    ) {}

    public function handle(ChannelAccount $account, CallEvent $in): ?Call
    {
        if ($in->event !== 'terminate') {
            return null;
        }
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return null;
        }

        return $this->current->run($workspace, function () use ($account, $in): ?Call {
            $call = Call::query()->where('channel_account_id', $account->id)->where('provider_call_id', $in->providerCallId)->first();
            if ($call === null) {
                return null; // nunca sonó aquí (las llamadas estaban apagadas): no hay nada que cerrar
            }
            $failed = $in->status === 'FAILED';
            $ended = $in->endedAt ?? now();
            if ($call->status === Call::RINGING) {
                $this->lifecycle->finish($call, [Call::RINGING], Call::MISSED, ['end_reason' => $failed ? 'failed' : 'customer', 'ended_at' => $ended]);
            } elseif ($call->status === Call::ANSWERED) {
                $duration = $in->duration ?? ($call->answered_at !== null ? max(0, (int) $call->answered_at->diffInSeconds($ended)) : null);
                $this->lifecycle->finish($call, [Call::ANSWERED], $failed && ! $duration ? Call::FAILED : Call::COMPLETED, [
                    'end_reason' => $failed ? 'failed' : 'customer', 'ended_at' => $ended, 'duration_seconds' => $duration,
                ]);
            } elseif ($in->duration !== null && $call->answered_at !== null) {
                // Ya terminó aquí (colgó alguien del equipo): la duración de Meta es la buena.
                $call->forceFill(['duration_seconds' => $in->duration])->save();
            }

            return $call->refresh();
        });
    }
}
