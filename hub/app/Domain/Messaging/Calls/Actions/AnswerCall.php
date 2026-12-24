<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallingFailed;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Calls\Support\CallOffer;
use App\Domain\Messaging\Calls\Support\CallRinging;
use App\Domain\Messaging\Calls\Support\CallUnavailable;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;

/**
 * «Contestar» en la bandeja (0.35.0): **la primera persona gana** con un `UPDATE` condicional (`ringing` y sin
 * `answered_by`); a las demás deja de sonarles. Después `pre_accept` y `accept` a Meta con la respuesta SDP del
 * navegador (la misma en los dos; `accept` con `recording` y `transcription` en `DISABLED`, `MetaCalling::payload`). El
 * chat queda con quien contestó si no tenía dueño y la IA se pausa en ese chat, como cuando una persona responde.
 */
final class AnswerCall
{
    public function __construct(
        private readonly MetaCalling $meta,
        private readonly CallRinging $ringing,
        private readonly CallLifecycle $lifecycle,
        private readonly AssignConversation $assign,
        private readonly UpdateConversation $conversations,
    ) {}

    /** @throws CallUnavailable */
    public function handle(Call $call, string $userId, string $sdp): Call
    {
        $won = Call::query()->whereKey($call->id)->where('status', Call::RINGING)->whereNull('answered_by')
            ->update(['status' => Call::ANSWERED, 'answered_by' => $userId, 'answered_at' => now(), 'updated_at' => now()]) === 1;
        if (! $won) {
            $call->refresh();
            throw $call->status === Call::ANSWERED
                ? new CallUnavailable('taken', __('Otra persona del equipo ya contestó esta llamada.'))
                : new CallUnavailable('ended', __('La llamada ya terminó.'));
        }
        $call->refresh();
        CallOffer::forget($call->workspace_id, $call->id);
        $this->ringing->stop($call, $userId);
        $account = ChannelAccount::query()->find($call->channel_account_id);
        try {
            if ($account === null) {
                throw new CallingFailed(__('El número ya no está conectado.'));
            }
            $this->meta->act($account, $call->provider_call_id, 'pre_accept', $sdp);
            $this->meta->act($account, $call->provider_call_id, 'accept', $sdp);
        } catch (CallingFailed $e) {
            $this->lifecycle->finish($call, [Call::ANSWERED], Call::FAILED, ['end_reason' => 'failed']);
            throw new CallUnavailable('meta', $e->getMessage());
        }
        $conversation = $call->conversation_id !== null ? Conversation::query()->find($call->conversation_id) : null;
        if ($conversation !== null) {
            if ($conversation->assignee_id === null) {
                try {
                    $this->assign->assign($conversation, $userId, $userId);
                } catch (\InvalidArgumentException) {
                    // Sin la bandeja en este espacio de trabajo no se le asigna; la llamada sigue igual.
                }
            }
            // Una persona atiende: la IA se pausa en ese chat y el chat deja de esperar.
            $this->conversations->pauseForTeam($conversation->refresh(), $userId, true);
            $conversation->forceFill(['awaiting_since' => null, 'answered_at' => now(), 'unread_count' => 0])->save();
            event(new InboxUpdated($call->workspace_id, $conversation->publicId(), 'call', $conversation->assignee_id));
        }

        return $call->refresh();
    }
}
