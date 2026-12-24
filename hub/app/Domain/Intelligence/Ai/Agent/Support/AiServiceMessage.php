<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Inbox\Actions\SendTextParts;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;

/**
 * Un mensaje de servicio de la IA en un chat sin pasar por el modelo (0.22.0): la espera del revisor, las respuestas a una
 * confirmación de una acción y lo que sale cuando vence una revisión. Sale por el despachador (la ventana de 24 h la
 * revisa `SendPolicy`) y en la bandeja queda como de la IA (evento `message` con el actor `ai`), igual que lo que escribe
 * el agente y la agenda en el chat.
 */
final class AiServiceMessage
{
    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly SendTextParts $parts) {}

    /**
     * @param  array<string, mixed>|null  $interactive  botones o lista (WhatsAppInteractive) con el texto como cuerpo
     * @return string|null el id del mensaje si salió
     */
    public function send(Conversation $conversation, string $text, string $idempotencyKey, ?array $interactive = null): ?string
    {
        $result = $this->deliver($conversation, $text, $idempotencyKey, $interactive);

        return $result->sent() ? $result->messageId : null;
    }

    /**
     * Lo mismo, con lo que contestó el despachador: una acción del chat dice por qué no salió (0.79.0).
     *
     * @param  array<string, mixed>|null  $interactive
     */
    public function deliver(Conversation $conversation, string $text, string $idempotencyKey, ?array $interactive = null): DispatchResult
    {
        if ($conversation->contact_id === null || trim($text) === '') {
            return DispatchResult::denied('no_address');
        }
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account?->channel instanceof Channel ? $account->channel : Channel::WhatsApp;
        // Un texto que no cabe en un mensaje del canal sale en varios (0.84.0).
        [$first, $more] = $interactive === null ? $this->parts->split($account, $text) : [$text, []];
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            $conversation->workspace_id, $conversation->contact_id, $channel, MessageKind::Service, 'inbox',
            sourceId: $conversation->id, context: array_filter(['text' => $first, 'interactive' => $interactive]), idempotencyKey: $idempotencyKey,
            channelAccountId: $conversation->channel_account_id,
        ));
        if (! $result->sent() || $result->messageId === null) {
            return $result;
        }
        Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
        ResponseClock::ai($conversation);
        $waited = Undelivered::waited($conversation->awaiting_since);
        $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now(), 'answered_at' => now(), 'awaiting_since' => null])->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', 'ai', ['message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text'] + $waited);
        Undelivered::check($result->messageId); // pudo fallar antes de llegar aquí (0.84.0)
        $this->parts->handle($conversation, $result->messageId, $more, 'ai');
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));

        return $result;
    }
}
