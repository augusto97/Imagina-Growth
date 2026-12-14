<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\ChatRating;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Manda «¿Cómo te atendimos?» (0.47.0, `ChatRating`) un minuto después de cerrar el chat, si sigue cerrado con el mismo
 * cierre (`resolved_at`): «Deshacer» o un mensaje nuevo del cliente lo frenan. Es servicio por el despachador
 * (`SendPolicy` mira la ventana de 24 horas), con la clave `auto:rating:{chat}:{cierre}`; deja el evento `rating_asked`
 * con a quién se atribuye (`ChatRating::attribution`), que copia la respuesta.
 */
final class SendChatRating implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @param array{user?: string, ai: bool} $attribution */
    public function __construct(public string $workspaceIdValue, public string $conversationId, public int $closedAt, public array $attribution)
    {
        $this->onQueue('default');
    }

    /** Lo llama `UpdateConversation::status` al cerrar; no hace nada si la encuesta no aplica. */
    public static function afterClose(Conversation $conversation, string $actor): void
    {
        $workspace = Workspace::query()->find($conversation->workspace_id);
        $closed = $conversation->resolved_at;
        if ($workspace === null || $closed === null || ! ChatRating::due($workspace, $conversation, $actor)) {
            return;
        }
        self::dispatch($workspace->id, $conversation->id, $closed->getTimestamp(), ChatRating::attribution($conversation, $actor))
            ->delay(ChatRating::DELAY_SECONDS);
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

    public function handle(MessageDispatcher $dispatcher): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $conversation = Conversation::query()->find($this->conversationId);
        if ($workspace === null || $conversation === null || $conversation->contact_id === null || $conversation->status !== 'closed'
            || $conversation->resolved_at?->getTimestamp() !== $this->closedAt) {
            return;
        }
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account?->channel instanceof Channel ? $account->channel : Channel::WhatsApp;
        $result = $dispatcher->dispatch(new OutboundMessage(
            $workspace->id, $conversation->contact_id, $channel, MessageKind::Service, 'inbox',
            sourceId: $conversation->id, context: ChatRating::question(), idempotencyKey: ChatRating::KEY_PREFIX.$conversation->id.':'.$this->closedAt,
            channelAccountId: $conversation->channel_account_id,
        ));
        if (! $result->sent() || $result->messageId === null) {
            return;
        }
        Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
        $conversation->forceFill(['last_outbound_at' => now()])->save();
        ConversationEvent::record($workspace->id, $conversation->id, 'message', AutoReply::ACTOR, [
            'message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'interactive', 'auto' => 'rating',
        ]);
        ConversationEvent::record($workspace->id, $conversation->id, ChatRating::ASKED, AutoReply::ACTOR, $this->attribution);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
    }
}
