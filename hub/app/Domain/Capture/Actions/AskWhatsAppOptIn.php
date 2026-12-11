<?php

declare(strict_types=1);

namespace App\Domain\Capture\Actions;

use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Capture\Support\WhatsAppOptIn;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;

/**
 * Envía la pregunta «¿Quieres recibir ofertas y novedades…?» con «Sí, quiero» y «No, gracias» en un chat de WhatsApp
 * abierto (0.33.0, K12): la misma de `WhatsAppOptIn` (el texto legal vigente, numerada en un WhatsApp sin botones),
 * como mensaje de **servicio** por el despachador (pasa por `SendPolicy`), solo si `TeamOptIn::state` dice `available`.
 * No pausa la IA ni cuenta como respuesta del equipo; deja el evento `optin_asked` con quién lo pidió.
 */
final class AskWhatsAppOptIn
{
    public function __construct(
        private readonly WhatsAppOptIn $optIn,
        private readonly MessageDispatcher $dispatcher,
    ) {}

    /**
     * @return array{status: string, state: string, message_id: string|null, reason: string|null}
     */
    public function handle(Workspace $workspace, Contact $contact, Conversation $conversation, string $userId): array
    {
        $lock = Cache::lock('ws:'.$workspace->id.':optin-ask:'.$contact->id, 10);
        if (! $lock->get()) {
            return ['status' => 'unavailable', 'state' => 'asked_recently', 'message_id' => null, 'reason' => null];
        }
        try {
            $state = TeamOptIn::state($contact, $conversation)['state'];
            if ($state !== TeamOptIn::AVAILABLE) {
                return ['status' => 'unavailable', 'state' => $state, 'message_id' => null, 'reason' => null];
            }
            $account = ChannelAccount::query()->find($conversation->channel_account_id);
            $question = $this->optIn->question($workspace, $account, TeamOptIn::ref($conversation));
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::WhatsApp, kind: MessageKind::Service,
                sourceType: 'inbox', sourceId: $conversation->id, context: ['text' => $question['text'], 'interactive' => $question['interactive']],
                idempotencyKey: 'optin-team:'.$conversation->id.':'.now()->format('YmdHi'), channelAccountId: $conversation->channel_account_id,
                humanAgent: true,
            ));
            if (! $result->sent() || $result->messageId === null) {
                return ['status' => $result->status, 'state' => $state, 'message_id' => null, 'reason' => $result->reason];
            }
            Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
            $conversation->forceFill(['last_outbound_at' => now()])->save();
            $messageId = PrefixedId::encode(Message::ID_PREFIX, $result->messageId);
            if ($result->status !== DispatchResult::DUPLICATE) {
                ConversationEvent::record($workspace->id, $conversation->id, TeamOptIn::ASKED, $userId, ['message' => $messageId]);
            }

            return ['status' => $result->status, 'state' => 'asked_recently', 'message_id' => $messageId, 'reason' => null];
        } finally {
            $lock->release();
        }
    }
}
