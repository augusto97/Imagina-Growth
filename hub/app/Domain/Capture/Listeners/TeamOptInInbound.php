<?php

declare(strict_types=1);

namespace App\Domain\Capture\Listeners;

use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Capture\Support\WhatsAppOptIn;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * La respuesta a «Pedir permiso» del equipo (0.32.0, K12; `TeamOptIn`): el toque a «Sí, quiero» (o «1» en un WhatsApp
 * sin botones, que `InboundHandler` traduce al botón) registra el consentimiento de marketing por WhatsApp con la misma
 * prueba de los otros orígenes (`WhatsAppOptIn::grant`, `prompt = team_request`, quién lo pidió y cuándo) y responde la
 * confirmación; «No, gracias» responde que solo le escribirán para lo que pregunte y no se le vuelve a ofrecer en
 * `TeamOptIn::DECLINED_DAYS`. Solo vale el toque de la persona del chat en el que se preguntó (o del contacto en el
 * que se fusionó) y solo si se preguntó. El agente de IA no contesta encima (`WhatsAppOptIn::isButton`).
 */
final class TeamOptInInbound implements ShouldQueue
{
    public string $queue = 'default';

    public int $tries = 3;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly MessageDispatcher $dispatcher,
        private readonly WhatsAppOptIn $optIn,
    ) {}

    /** Solo el toque de un botón por WhatsApp le sirve (0.42.0): con un texto no se encola. */
    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->mayBe(whatsapp: true);
    }

    public function handle(InboundMessageReceived $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $message = Message::query()->find($event->messageId);
            if ($message === null || $message->direction !== 'in' || $message->channel !== Channel::WhatsApp) {
                return;
            }
            $payload = (string) (((array) $message->payload)['button_payload'] ?? '');
            $tap = TeamOptIn::parse($payload);
            if ($tap === null) {
                return;
            }
            $conversation = Conversation::query()->find($tap['conversation']);
            if ($conversation === null || ! $this->samePerson($conversation->contact_id, $event->contactId)) {
                return;
            }
            $asked = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', TeamOptIn::ASKED)->orderByDesc('id')->first();
            if ($asked === null) {
                return;
            }
            if ($tap['y']) {
                $this->optIn->grant($workspace, $event->contactId, $message, $payload, [
                    'prompt' => 'team_request', 'conversation' => $conversation->publicId(),
                    'asked_by' => $asked->actor, 'asked_at' => $asked->created_at->toIso8601String(),
                ]);
            }
            ConversationEvent::record($workspace->id, $conversation->id, TeamOptIn::ANSWERED, 'contact', ['answer' => $tap['y'] ? 'yes' : 'no']);
            $this->reply($workspace, $event, $message, $conversation, $tap['y'] ? WhatsAppOptIn::acceptedText() : WhatsAppOptIn::declinedText());
        });
    }

    private function samePerson(string $askedContactId, string $contactId): bool
    {
        if ($askedContactId === $contactId) {
            return true;
        }
        $merged = Contact::query()->find($askedContactId)?->getAttribute('merged_into_id');

        return is_string($merged) && $merged === $contactId;
    }

    private function reply(Workspace $workspace, InboundMessageReceived $event, Message $inbound, Conversation $conversation, string $text): void
    {
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $event->contactId, channel: Channel::WhatsApp, kind: MessageKind::Service, sourceType: 'inbox',
            sourceId: $conversation->id, context: ['text' => $text], idempotencyKey: 'optin-team-answer:'.$inbound->id,
            channelAccountId: $inbound->channel_account_id,
        ));
        if ($result->sent() && $result->messageId !== null) {
            $id = $event->conversationId ?? $conversation->id;
            Message::query()->whereKey($result->messageId)->update(['conversation_id' => $id]);
            // El toque ya tiene su respuesta (0.73.0): el seguimiento automático sigue donde iba. Si el chat esperaba al equipo
            // por otra cosa, sigue esperando (`OnInboundMessage` no cuenta el toque).
            Conversation::query()->find($id)?->forceFill(['last_outbound_at' => now(), 'last_message_at' => now()])->save();
        }
    }
}
