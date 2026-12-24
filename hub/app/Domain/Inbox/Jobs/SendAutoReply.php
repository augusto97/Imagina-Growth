<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Cases\Listeners\CaseClaimInbound;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\SalesQuotes\Chat\QuoteButtonReply;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Manda la bienvenida o la ausencia (0.32.0, C10, `AutoReply`) que decidió `OnInboundMessage`. Es un mensaje de
 * servicio por el despachador (`SendPolicy` revisa la ventana y la baja), con la clave `auto:{chat}:{mensaje}` (un
 * reintento no duplica). Si alguien (el equipo o la IA) ya respondió después de ese mensaje, no sale. No cuenta como
 * respuesta: el chat sigue esperando a una persona (`awaiting_since`) y no cambia el modo de la IA.
 */
final class SendAutoReply implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public string $workspaceIdValue, public string $conversationId, public string $messageId, public string $kind)
    {
        $this->onQueue('default');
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
        if ($workspace === null || $conversation === null || $conversation->contact_id === null || ! in_array($this->kind, AutoReply::KINDS, true)) {
            return;
        }
        $answered = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')->where('id', '>', $this->messageId)->exists();
        // Al leerlo con su contexto resultó ser una charla personal (0.84.0): la bienvenida del negocio sobra. También si alguien del
        // equipo ya le está contestando (0.88.0, `HeldSends`).
        if ($answered || PersonalTalk::inChat($conversation) || HeldSends::pending($conversation->id)) {
            return;
        }
        // «Recibirlo por WhatsApp» de la página de un caso (0.91.0): le contesta CaseClaimInbound. Y los botones del recordatorio de una
        // cotización (0.92.0), QuoteButtonReply.
        $message = Message::query()->find($this->messageId);
        if ($message !== null && (CaseClaimInbound::handles($conversation, $message) || QuoteButtonReply::handles($message))) {
            return;
        }
        $text = AutoReply::text($workspace, AgentSettings::current($workspace->id), $this->kind);
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account?->channel instanceof Channel ? $account->channel : Channel::WhatsApp;
        $result = $dispatcher->dispatch(new OutboundMessage(
            $workspace->id, $conversation->contact_id, $channel, MessageKind::Service, 'inbox',
            sourceId: $conversation->id, context: ['text' => $text], idempotencyKey: AutoReply::KEY_PREFIX.$conversation->id.':'.$this->messageId,
            channelAccountId: $conversation->channel_account_id,
        ));
        if (! $result->sent() || $result->messageId === null) {
            return;
        }
        Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
        $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now()])->save();
        ConversationEvent::record($workspace->id, $conversation->id, 'message', AutoReply::ACTOR, [
            'message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text', 'auto' => $this->kind,
        ]);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
    }
}
