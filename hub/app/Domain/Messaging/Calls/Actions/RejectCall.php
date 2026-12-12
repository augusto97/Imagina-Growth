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
 * «Rechazar» en la bandeja (0.35.0): `reject` a Meta (el cliente ve que no se contestó) y la llamada queda `rejected`
 * con quién la rechazó; a las demás personas deja de sonarles y el chat queda esperando a una persona.
 */
final class RejectCall
{
    public function __construct(
        private readonly MetaCalling $meta,
        private readonly CallLifecycle $lifecycle,
    ) {}

    /** @throws CallUnavailable */
    public function handle(Call $call, string $userId): Call
    {
        if (! $this->lifecycle->finish($call, [Call::RINGING], Call::REJECTED, ['end_reason' => 'rejected', 'rejected_by' => $userId])) {
            throw new CallUnavailable('ended', __('La llamada ya no está sonando.'));
        }
        $account = ChannelAccount::query()->find($call->channel_account_id);
        if ($account !== null) {
            try {
                $this->meta->act($account, $call->provider_call_id, 'reject');
            } catch (CallingFailed $e) {
                Log::warning('igr.calls.reject_failed', ['call' => $call->id, 'code' => $e->metaCode]);
            }
        }

        return $call->refresh();
    }
}
