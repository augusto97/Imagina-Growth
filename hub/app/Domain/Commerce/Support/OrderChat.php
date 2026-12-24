<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;

/**
 * Lo que los pedidos desde el chat le dicen al cliente (0.48.0): la pregunta con los botones y la respuesta después de
 * tocarlos. Siempre de servicio, por el número del chat y con `SendPolicy` (fuera de las 24 horas no sale). El mensaje
 * queda en la conversación con su autor: la persona del equipo, `ai` o `auto` (la respuesta automática a un toque).
 */
final class OrderChat
{
    public function __construct(private readonly MessageDispatcher $dispatcher) {}

    /** @param array<string, mixed>|null $interactive */
    public function say(Conversation $conversation, string $text, ?array $interactive, string $key, string $actor): DispatchResult
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        if ($account === null) {
            return DispatchResult::denied('no_account');
        }
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $conversation->workspace_id, contactId: $conversation->contact_id, channel: $account->channel,
            kind: MessageKind::Service, sourceType: 'inbox', sourceId: $conversation->id,
            context: array_filter(['text' => $text, 'interactive' => $interactive]),
            idempotencyKey: $key, channelAccountId: $conversation->channel_account_id,
            humanAgent: ! in_array($actor, ['ai', 'auto'], true),
        ));
        if ($result->status === 'queued' && $result->messageId !== null) {
            Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
            $waited = Undelivered::waited($conversation->awaiting_since);
            $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now(), 'answered_at' => now(), 'awaiting_since' => null])->save();
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', $actor, [
                'message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text',
            ] + $waited);
            Undelivered::check($result->messageId); // pudo fallar antes de llegar aquí (0.84.0)
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
        }

        return $result;
    }
}
