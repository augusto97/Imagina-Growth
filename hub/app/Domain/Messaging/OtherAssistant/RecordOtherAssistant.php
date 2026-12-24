<?php

declare(strict_types=1);

namespace App\Domain\Messaging\OtherAssistant;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AgentWake;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Messaging\Support\WhatsAppUserId;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Lo que hace el otro asistente en un chat (0.87.0, docs/diseno/agente-pregunta-equipo.md §8):
 *
 * - `reply`: lo que contestó se ve en el chat como «Otro asistente». No salió de aquí: sin `sent_at`, no se cobra, no se atribuye y no
 *   emite eventos `message.*`. Tampoco es una respuesta del equipo: no pausa a la IA ni mide el tiempo de respuesta. Una plantilla
 *   suya (una campaña de otra herramienta) solo se ve en los chats que ya existen, para no llenar la bandeja.
 * - `handover`: Meta avisa que el chat cambió de manos. Si nos lo pasan, el chat queda esperando respuesta: contesta nuestra IA si
 *   le toca o se le avisa a quien atiende.
 */
final class RecordOtherAssistant
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly BusinessAppContacts $contacts,
        private readonly OtherAssistantSignals $signals,
        private readonly AssignConversation $assign,
    ) {}

    public function reply(ChannelAccount $account, OtherAssistantReply $reply): ?Message
    {
        $workspace = Workspace::query()->find($account->workspace_id);

        return $workspace === null ? null : $this->current->run($workspace, function () use ($workspace, $account, $reply): ?Message {
            if (Message::query()->where('channel_account_id', $account->id)->where('provider_message_id', $reply->providerMessageId)->exists()) {
                return null; // Meta reintentó el aviso
            }
            $contact = $this->person($workspace, $reply->phone, $reply->userId, create: ! $reply->isTemplate());
            $chat = match (true) {
                $contact === null => null,
                $reply->isTemplate() => Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->first(),
                default => OpenChat::for($account, $contact->id),
            };
            if ($contact === null || $chat === null || ($reply->isTemplate() && self::isOurs($chat, $reply))) {
                return null;
            }
            $signal = null;
            try {
                $message = DB::transaction(function () use ($account, $contact, $chat, $reply, &$signal): Message {
                    $message = self::store($account, $contact, $chat, $reply);
                    // Solo quien tiene el chat puede mandar un mensaje normal; una plantilla no dice de quién es.
                    if (! $reply->isTemplate() && OtherAssistantSignals::take($chat, $reply->at)) {
                        $signal = OtherAssistantSignals::TAKEN;
                    }
                    foreach (['last_outbound_at', 'last_message_at'] as $key) {
                        $chat->forceFill([$key => $chat->{$key} !== null && $chat->{$key}->greaterThan($reply->at) ? $chat->{$key} : $reply->at]);
                    }
                    if (! $reply->isTemplate() && ($chat->last_inbound_at === null || $reply->at->greaterThanOrEqualTo($chat->last_inbound_at))) {
                        $chat->forceFill(['awaiting_since' => null, 'answered_at' => $reply->at]);
                    }
                    $chat->save();
                    ConversationEvent::record($chat->workspace_id, $chat->id, 'message', OtherAssistant::ACTOR, ['message' => $message->publicId(), 'type' => $reply->type]);

                    return $message;
                });
            } catch (UniqueConstraintViolationException) {
                return null; // otro proceso guardó el mismo a la vez
            }
            event(new InboxUpdated($workspace->id, $chat->publicId(), 'outbound', $chat->assignee_id));
            $this->signals->after($account, $chat, $signal, visible: true);

            return $message;
        });
    }

    public function handover(ChannelAccount $account, ChatHandover $handover): void
    {
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null || ! OtherAssistant::applies($account)) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $account, $handover): void {
            $passed = $handover->state === ChatHandover::PASSED;
            // Que otro tome el chat de alguien que no está aquí no crea nada; si nos lo pasan, hay que poder atenderlo.
            $contact = $this->person($workspace, $handover->phone, null, create: $passed);
            $chat = match (true) {
                $contact === null => null,
                $passed => OpenChat::for($account, $contact->id),
                default => Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->first(),
            };
            if ($contact === null || $chat === null) {
                return;
            }
            if ($passed) {
                $this->passed($workspace, $account, $contact, $chat, $handover);

                return;
            }
            $taken = OtherAssistantSignals::take($chat, $handover->at, $handover->role);
            if ($chat->isDirty()) {
                $chat->save();
                event(new InboxUpdated($workspace->id, $chat->publicId(), OtherAssistant::EVENT, $chat->assignee_id));
            }
            $this->signals->after($account, $chat, $taken ? OtherAssistantSignals::TAKEN : null);
        });
    }

    /** Otro asistente nos pasó el chat: la persona espera respuesta de aquí. */
    private function passed(Workspace $workspace, ChannelAccount $account, Contact $contact, Conversation $chat, ChatHandover $handover): void
    {
        $repeated = ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', OtherAssistant::EVENT)->orderByDesc('id')->first();
        if (($chat->other_assistant_at !== null && $chat->other_assistant_at->greaterThan($handover->at))
            || (($repeated->data['state'] ?? null) === ChatHandover::PASSED && ($repeated->data['at'] ?? null) === $handover->at->getTimestamp())) {
            return; // otro lo volvió a tomar después, o Meta repitió el aviso
        }
        // No sabíamos que lo tenía otro: es la prueba de que en este número contesta alguien más.
        $signal = OtherAssistant::holds($chat, $handover->at) ? null : OtherAssistantSignals::TAKEN;
        OtherAssistantSignals::free($chat, ChatHandover::PASSED, $handover->role, $handover->at);
        if ($chat->isBlocked()) {
            $chat->save();

            return;
        }
        $wasOpen = $chat->opened_at !== null && $chat->resolved_at === null;
        if (! $wasOpen && ! ResponseClock::reopen($chat, $handover->at)) {
            $chat->forceFill(['opened_at' => $handover->at]);
        }
        // Meta suelta el chat a las 24 horas sin mensajes de la persona: si no vimos el último, escribió hace menos que eso.
        if ($chat->last_inbound_at === null || $chat->last_inbound_at->lessThan($handover->at->subHours(OtherAssistant::HOURS))) {
            $chat->forceFill(['window_expires_at' => $handover->at->addHours(OtherAssistant::HOURS)]);
        }
        $chat->forceFill(['status' => 'open', 'awaiting_since' => $chat->awaiting_since ?? $handover->at,
            'last_message_at' => $chat->last_message_at !== null && $chat->last_message_at->greaterThan($handover->at) ? $chat->last_message_at : $handover->at])->save();
        if (! $wasOpen) {
            ConversationEvent::record($workspace->id, $chat->id, 'opened', 'system');
        }
        $relation = ContactRelationship::contactFlags($contact);
        $assignee = $relation['alerts'] ? $this->assign->auto($chat, [], ! $wasOpen) : $chat->assignee_id;
        event(new InboxUpdated($workspace->id, $chat->publicId(), 'handoff', $assignee));
        $last = Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->orderByDesc('created_at')->orderByDesc('id')->first();
        $ai = $last !== null && $relation['ai'] && $account->acceptsSends()
            && AgentWake::for($workspace, $chat, $last, AgentSettings::current($workspace->id), $relation['alerts']) !== null;
        if ($relation['alerts'] && ! $ai) {
            $this->tell($workspace, $chat, $handover, $assignee);
        }
        if ($relation['alerts']) {
            WatchResponseTime::begin($chat, $handover->at); // lo que escribió mientras lo tenía otro no se contaba (0.88.0)
        }
        $this->signals->after($account, $chat, $signal);
    }

    private function tell(Workspace $workspace, Conversation $chat, ChatHandover $handover, ?string $assignee): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.handoff', group: 'conversations', title: __('Otro asistente te pasó el chat de :name', ['name' => ChatPreview::name($chat)]),
            body: __('Lo atendía otra herramienta conectada a tu número. Ahora espera tu respuesta.'), path: 'bandeja/'.$chat->publicId(),
            dedupe: 'handover:'.$chat->id.':'.$handover->at->getTimestamp(), subjectType: 'conversation', subjectId: $chat->id,
            userIds: InboxAlerts::targets($workspace, $assignee, $chat->team_id), contactId: $chat->contact_id, quoteChat: $chat->id,
        ));
    }

    /** ¿Puede ser una plantilla nuestra que se está enviando justo ahora y cuyo ID todavía no se guardó? */
    private static function isOurs(Conversation $chat, OtherAssistantReply $reply): bool
    {
        return Message::query()->where('contact_id', $chat->contact_id)->where('channel_account_id', $chat->channel_account_id)->where('direction', 'out')
            ->whereIn('status', ['queued', 'sending'])->whereNull('provider_message_id')->where('created_at', '>=', now()->subMinutes(5))->get(['id', 'payload'])
            ->contains(fn (Message $m): bool => data_get($m->payload, 'wa.name') === $reply->template);
    }

    private static function store(ChannelAccount $account, Contact $contact, Conversation $chat, OtherAssistantReply $reply): Message
    {
        $message = new Message([
            'workspace_id' => $account->workspace_id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'channel_account_id' => $account->id,
            'channel' => $account->channel, 'provider' => $account->provider, 'provider_message_id' => $reply->providerMessageId,
            'direction' => 'out', 'kind' => MessageKind::Service, 'source_type' => OtherAssistant::SOURCE, 'idempotency_key' => 'oa:'.$reply->providerMessageId,
            'status' => 'sent', 'queued_at' => $reply->at,
            'payload' => array_filter(['type' => $reply->type, 'text' => $reply->text, 'wa' => $reply->template !== null ? ['name' => $reply->template] : null,
                'location' => $reply->location, 'contacts' => $reply->contacts, 'via' => OtherAssistant::SOURCE], fn ($v) => $v !== null),
        ]);
        $message->setCreatedAt($reply->at);
        $message->save();

        return $message;
    }

    private function person(Workspace $workspace, ?string $digits, ?string $userId, bool $create): ?Contact
    {
        $contact = $this->contacts->find($workspace, $digits, $userId);
        if ($contact !== null || ! $create) {
            return $contact;
        }
        $e164 = $digits !== null ? Phone::toE164('+'.$digits, strtoupper((string) ($workspace->country ?: 'CO'))) : null;

        return match (true) {
            $e164 !== null => PhoneContact::findOrCreate($workspace, $e164),
            $userId !== null => WhatsAppUserId::contactFor($workspace, $userId),
            default => null,
        };
    }
}
