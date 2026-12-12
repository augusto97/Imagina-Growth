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
 *
 * Una que hizo el negocio (0.36.0) y nadie contestó queda `missed` con `unanswered` (cuenta para la racha del permiso).
 * Si Meta manda el costo real, va a `cost_minor` y `currency`.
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
            if ($in->cost !== null) {
                $call->forceFill(['cost_minor' => $in->cost['minor'], 'currency' => $in->cost['currency']])->save();
            }
            if ($call->status === Call::RINGING) {
                $reason = $failed ? 'failed' : ($call->isOutbound() ? 'unanswered' : 'customer');
                $this->lifecycle->finish($call, [Call::RINGING], Call::MISSED, ['end_reason' => $reason, 'ended_at' => $ended]);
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
