<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Listeners;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Forms\Models\ChatFormSend;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Quotes\Actions\RequestQuote;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Quotes\Support\QuoteEngine;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Qualification\RecordQualificationAnswer;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * La persona llenó un formulario de WhatsApp (0.52.0, modulos.md M11). `InboundHandler` ya dejó en el mensaje el resumen
 * legible y, cifradas, las respuestas (`payload.form`); aquí se aplican:
 *
 * - **Agendar:** la cita la hace `ChatBookingReply` con el mismo toque de la agenda (`bk1:`); aquí solo queda el envío
 *   como respondido.
 * - **Cotizar:** `QuoteEngine::estimate` con las respuestas, la cotización y su lead (`RequestQuote`, sin repetir la misma
 *   en 24 h) y la respuesta con el rango al instante, sin pasar por la IA.
 * - **Calificar:** las respuestas en el lead abierto (o uno nuevo por WhatsApp, si los leads del chat no están apagados)
 *   con `RecordQualificationAnswer` (actor `form`) y un «gracias».
 *
 * Corre en la cola `default`, fuera del webhook de Meta. La respuesta lleva la clave del entrante (`auto:form:{id}`): un
 * reintento no la repite y no cuenta como respuesta de una persona (`AutoReply::KEY_PREFIX`).
 */
final class ApplyChatFormReply implements ShouldQueue
{
    public const KEY_PREFIX = AutoReply::KEY_PREFIX.'form:';

    public string $queue = 'default';

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly MessageDispatcher $dispatcher,
        private readonly RequestQuote $quotes,
        private readonly RecordQualificationAnswer $qualification,
        private readonly LeadIntake $intake,
    ) {}

    /** Solo una respuesta con `button_payload` (el formulario la trae): con un texto no se encola. */
    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->mayBe();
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
            $form = $message !== null ? (((array) $message->payload)['form'] ?? null) : null;
            if ($message === null || ! is_array($form) || ! is_string($form['send'] ?? null)) {
                return;
            }
            $send = ChatFormSend::findByPublicId($form['send']);
            if ($send === null || $send->workspace_id !== $workspace->id || $send->contact_id !== $event->contactId) {
                return;
            }
            // El que salió en una plantilla no tenía chat (0.81.0): es el de la respuesta.
            $conversation = Conversation::query()->find($send->conversation_id ?? $message->conversation_id);
            $answers = (array) ($form['answers'] ?? []);
            try {
                $outcome = match ($send->kind) {
                    'booking' => ['outcome' => isset($answers['slot']) ? 'booking' : 'no_slot'],
                    'quote' => $this->quote($workspace, $send, $answers, $conversation),
                    default => $this->qualify($workspace, $send, $answers, $conversation, $message),
                };
            } catch (Throwable $e) {
                report($e);
                $outcome = ['outcome' => 'error', 'reply' => __('Recibimos tus respuestas. Una persona del equipo te escribe en breve.')];
            }
            if (isset($outcome['reply'])) {
                $this->reply($workspace, $event->contactId, $message, $conversation, (string) $outcome['reply']);
            }
            $result = array_filter(['outcome' => $outcome['outcome'], 'quote' => $outcome['quote'] ?? null, 'lead' => $outcome['lead'] ?? null]);
            $send->forceFill(['status' => ChatFormSend::ANSWERED, 'answered_at' => now(), 'result' => $result])->save();
            if ($conversation !== null) {
                ConversationEvent::record($workspace->id, $conversation->id, 'chat_form', 'contact', [
                    'kind' => $send->kind, 'status' => 'answered', 'outcome' => $outcome['outcome'], 'name' => (string) (((array) $send->data)['title'] ?? ((array) $send->data)['service'] ?? ''),
                ]);
                event(new InboxUpdated($workspace->id, $conversation->publicId(), 'form', $conversation->assignee_id));
            }
        });
    }

    /**
     * @param  array<string, mixed>  $answers  `{fN: valor}`
     * @return array{outcome: string, reply: string, quote?: string, lead?: string}
     */
    private function quote(Workspace $workspace, ChatFormSend $send, array $answers, ?Conversation $conversation): array
    {
        $calculator = $send->source_id !== null ? QuoteCalculator::query()->find($send->source_id) : null;
        if ($calculator === null) {
            return ['outcome' => 'source', 'reply' => __('Recibimos tus datos. Una persona del equipo te confirma el precio en breve.')];
        }
        $fields = (array) (((array) $send->data)['fields'] ?? []);
        $input = [];
        foreach ($answers as $name => $value) {
            $field = $fields[$name] ?? null;
            if (! is_array($field)) {
                continue;
            }
            $input[(string) $field['key']] = match ($field['type']) {
                'number' => self::number($value),
                'checkbox' => array_values(array_map('strval', (array) $value)),
                default => is_array($value) ? (string) ($value[0] ?? '') : (string) $value,
            };
        }
        try {
            $estimate = QuoteEngine::estimate($calculator, $input);
        } catch (ValidationException) {
            return ['outcome' => 'invalid', 'reply' => __('Faltó un dato para calcular tu precio. Una persona del equipo te ayuda en breve.')];
        }
        $contact = Contact::query()->find($send->contact_id);
        $quote = Quote::query()->where('calculator_id', $calculator->id)->where('contact_id', $send->contact_id)
            ->where('created_at', '>=', now()->subDay())->orderByDesc('created_at')->get()
            ->first(fn (Quote $q) => $q->answers == $estimate['answers'])
            ?? $this->quotes->handle($workspace, $calculator, $estimate, $contact, null, null,
                ['channel' => 'whatsapp', 'medium' => 'chat', 'via' => 'whatsapp_form', 'conversation_id' => $conversation?->publicId()]);
        $currency = (string) (($calculator->definition['currency'] ?? null) ?: ($workspace->currency ?: 'COP'));
        $min = ProductPhotos::money($estimate['min'], $currency);
        $max = ProductPhotos::money($estimate['max'], $currency);
        $reply = $min === $max
            ? __('Tu cotización de :name: :amount.', ['name' => $calculator->name, 'amount' => $min])
            : __('Tu cotización de :name: entre :min y :max.', ['name' => $calculator->name, 'min' => $min, 'max' => $max]);
        $reply .= ' '.__('Es un estimado: el equipo te confirma el precio final.');
        $note = $calculator->definition['note'] ?? null;
        if (is_string($note) && trim($note) !== '') {
            $reply .= "\n\n".trim($note);
        }

        return array_filter([
            'outcome' => 'quoted', 'reply' => $reply, 'quote' => $quote->publicId(),
            'lead' => $quote->lead_id !== null ? PrefixedId::encode(Lead::ID_PREFIX, $quote->lead_id) : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  array<string, mixed>  $answers  `{fN: valor}`
     * @return array{outcome: string, reply: string, lead?: string}
     */
    private function qualify(Workspace $workspace, ChatFormSend $send, array $answers, ?Conversation $conversation, Message $message): array
    {
        $thanks = __('¡Gracias! Ya tenemos tus respuestas. Te escribimos en breve.');
        $set = $send->source_id !== null ? LeadQualificationSet::query()->find($send->source_id) : null;
        $lead = $set !== null ? (UpdateLeadBrief::openLead($send->contact_id) ?? $this->createLead($workspace, $send, $conversation)) : null;
        if ($set === null || $lead === null) {
            return ['outcome' => $set === null ? 'source' : 'no_lead', 'reply' => $thanks];
        }
        $fields = (array) (((array) $send->data)['fields'] ?? []);
        $saved = 0;
        foreach ($answers as $name => $value) {
            $field = $fields[$name] ?? null;
            if (! is_array($field) || is_array($value)) {
                continue;
            }
            $value = (string) $value;
            $options = (array) ($field['options'] ?? []);
            $quote = $options !== [] ? (string) ($options[$value] ?? $value) : $value;
            $done = $this->qualification->handle($workspace, $lead, $set, (string) $field['key'], $value, $quote, [$quote], $conversation, $message->id, 'form');
            $saved += ! empty($done['saved']) ? 1 : 0;
        }

        return ['outcome' => $saved > 0 ? 'qualified' : 'invalid', 'reply' => $thanks, 'lead' => $lead->publicId()];
    }

    /** Sin lead abierto: uno nuevo por WhatsApp con la regla de los leads del chat (`QualificationAgentTools::createLead`). */
    private function createLead(Workspace $workspace, ChatFormSend $send, ?Conversation $conversation): ?Lead
    {
        if ($conversation === null || LeadSettings::for($workspace->id)->chatLeads() === 'off') {
            return null;
        }
        $id = $this->intake->capture(new LeadIntakeInput(
            workspaceId: $workspace->id, contactId: $send->contact_id, origin: 'whatsapp', originRef: $conversation->id, source: ['channel' => 'whatsapp', 'via' => 'whatsapp_form'],
        ));
        $lead = $id !== null ? Lead::query()->find(preg_replace('/^[a-z]+_/', '', $id)) : null;

        return $lead !== null && $lead->isOpen() ? $lead : null;
    }

    /** El número como lo escribió (con coma decimal o no): `QuoteEngine` lo valida y un texto que no es número es error. */
    private static function number(mixed $value): string
    {
        return is_scalar($value) ? str_replace(',', '.', trim((string) $value)) : '';
    }

    private function reply(Workspace $workspace, string $contactId, Message $inbound, ?Conversation $conversation, string $text): void
    {
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contactId, channel: $inbound->channel,
            kind: MessageKind::Service, sourceType: 'inbox', sourceId: $conversation?->id, context: ['text' => $text],
            idempotencyKey: self::KEY_PREFIX.$inbound->id, channelAccountId: $conversation->channel_account_id ?? $inbound->channel_account_id,
        ));
        if ($conversation !== null && $result->sent() && $result->messageId !== null) {
            Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
            $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now()])->save();
            ConversationEvent::record($workspace->id, $conversation->id, 'message', AutoReply::ACTOR, ['message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text']);
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
        }
    }
}
