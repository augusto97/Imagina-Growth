<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Calls\Support\CallOffer;
use App\Domain\Messaging\Channels\Data\CallEvent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Lo que Meta cuenta de una llamada que hizo el negocio (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2):
 *
 * - `connect` con la respuesta SDP: va cifrada a la caché (`CallOffer::putAnswer`) y avisa a quien llamó
 *   (`call.connect`), que la pide por `GET inbox/calls/{id}`. Si llega antes de que `PlaceCall` guarde la llamada, espera
 *   cifrada unos segundos con la clave del ID de Meta (`takeEarly`).
 * - `ACCEPTED`: la persona contestó → `answered` (contesta quien llamó), aviso `call.accepted`.
 * - `REJECTED`: la rechazó → `rejected`. `RINGING` no cambia nada.
 *
 * El final (`terminate`) lo cierra `EndCall`, como las que entran.
 */
final class TrackOutboundCall
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly CallLifecycle $lifecycle,
    ) {}

    public function handle(ChannelAccount $account, CallEvent $in): ?Call
    {
        if ($in->direction !== 'out' || ! in_array($in->event, ['connect', 'status'], true)) {
            return null;
        }
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return null;
        }

        return $this->current->run($workspace, function () use ($workspace, $account, $in): ?Call {
            $call = Call::query()->where('channel_account_id', $account->id)->where('provider_call_id', $in->providerCallId)
                ->where('direction', 'out')->first();
            if ($in->event === 'connect') {
                if ($in->answerSdp === null) {
                    return $call;
                }
                if ($call === null) {
                    Cache::put(self::earlyKey($workspace->id, $account->id, $in->providerCallId), Crypt::encryptString($in->answerSdp), CallOffer::ttl());

                    return null;
                }
                if ($call->isRinging() && $call->placed_by !== null) {
                    CallOffer::putAnswer($workspace->id, $call->id, $in->answerSdp);
                    event(new CallSignal($workspace->id, $call->placed_by, 'call.connect', $call->id, $call->conversation_id, $call->status));
                }

                return $call;
            }
            if ($call === null) {
                return null;
            }
            if ($in->status === 'ACCEPTED') {
                $moved = Call::query()->whereKey($call->id)->where('status', Call::RINGING)->update([
                    'status' => Call::ANSWERED, 'answered_by' => $call->placed_by, 'answered_at' => $in->at, 'updated_at' => now(),
                ]) === 1;
                if ($moved && $call->placed_by !== null) {
                    event(new CallSignal($workspace->id, $call->placed_by, 'call.accepted', $call->id, $call->conversation_id, Call::ANSWERED));
                    $conversation = $call->conversation_id !== null ? Conversation::query()->find($call->conversation_id) : null;
                    if ($conversation !== null) {
                        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'call', $conversation->assignee_id));
                    }
                }
            } elseif ($in->status === 'REJECTED') {
                $this->lifecycle->finish($call, [Call::RINGING], Call::REJECTED, ['end_reason' => 'customer', 'ended_at' => $in->at]);
            }

            return $call->refresh();
        });
    }

    /** La respuesta SDP que llegó antes que la llamada guardada (se toma una vez). */
    public static function takeEarly(string $workspaceId, string $accountId, string $providerCallId): ?string
    {
        $value = Cache::pull(self::earlyKey($workspaceId, $accountId, $providerCallId));
        if (! is_string($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function earlyKey(string $workspaceId, string $accountId, string $providerCallId): string
    {
        return RedisKey::for($workspaceId, 'call:early:'.$accountId.':'.hash('sha256', $providerCallId));
    }
}
