<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Actions;

use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Forms\Models\ChatFormSend;
use App\Domain\Messaging\Forms\Support\ChatForms;
use App\Domain\Messaging\Forms\Support\FlowJson;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Manda un formulario de WhatsApp en un chat (0.52.0, modulos.md M11): agendar una cita de un servicio, cotizar con un
 * cotizador o responder las preguntas para calificar. Lo pide una persona desde la bandeja; la IA nunca lo manda.
 *
 * 1. `ChatForms` dice si se puede (número oficial con formularios, ventana de 24 h abierta, plan y fuente activa).
 * 2. Arma el JSON (`FlowJson`) y lo publica en Meta una sola vez por huella (`PublishChatForm`).
 * 3. Deja el envío en `chat_form_sends`: su ID público es el `flow_token` con el que vuelve la respuesta
 *    (`ChatFormReplies`). En agendar guarda el servicio y los horarios que se mostraron (cifrados).
 * 4. Lo manda como mensaje de servicio por `SendInboxMessage` (tipo `form`), así pasa por `SendPolicy` y el despachador.
 *
 * Lanza `ChatFormFailed` con el motivo en palabras (`plan`, `channel`, `window`, `source`, `slots`, `too_long`, `meta`, `send`).
 */
final class SendChatForm
{
    public const BODIES = [
        'booking' => 'Elige el día y la hora para :service.',
        'quote' => 'Llena estos datos y te digo el precio al instante.',
        'qualify' => 'Cuéntanos un poco más para ayudarte mejor.',
    ];

    public const CTAS = ['booking' => 'Agendar', 'quote' => 'Cotizar', 'qualify' => 'Responder'];

    public function __construct(
        private readonly ChatForms $forms,
        private readonly ChatSlots $slots,
        private readonly PublishChatForm $publish,
        private readonly SendInboxMessage $send,
        private readonly BookingRules $rules,
    ) {}

    /**
     * @return array{status: string, send_id: string, message_id: string|null, until: string|null, reason: string|null}
     *
     * @throws ChatFormFailed
     */
    public function handle(Conversation $conversation, string $kind, string $sourceId, string $actor, ?string $clientId = null): array
    {
        if (! in_array($kind, ChatForms::KINDS, true)) {
            throw new InvalidArgumentException(__('Tipo de formulario desconocido.'));
        }
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        if (! $this->forms->allowed($workspace, $kind)) {
            throw new ChatFormFailed(__('Tu plan no incluye este formulario.'), 'plan');
        }
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $blocked = $this->forms->blocked($conversation, $account);
        if ($blocked === 'channel' || $account === null) {
            throw new ChatFormFailed(__('Los formularios solo salen por un número oficial de WhatsApp conectado.'), 'channel');
        }
        if ($blocked === 'window') {
            throw new ChatFormFailed(__('La persona no ha escrito en las últimas 24 horas: el formulario solo sale dentro de esa ventana.'), 'window');
        }

        $built = $this->build($workspace, $conversation, $kind, $sourceId);
        $form = $this->publish->handle($account, $kind, $kind === 'booking' ? null : $built['source_id'], $built['json']);

        $record = ChatFormSend::query()->create([
            'workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'wa_form_id' => $form->id, 'kind' => $kind, 'source_id' => $built['source_id'], 'data' => $built['data'],
            'status' => ChatFormSend::SENT, 'actor' => $actor === 'ai' ? 'ai' : 'team', 'created_by' => $actor === 'ai' ? null : $actor,
        ]);
        $interactive = WhatsAppInteractive::flow(
            __(self::BODIES[$kind], ['service' => $built['name']]),
            __(self::CTAS[$kind]),
            (string) $form->meta_flow_id,
            $record->publicId(),
            FlowJson::SCREEN,
            $built['screen_data'],
        );

        $result = $this->send->handle($conversation, [
            'type' => 'form',
            'text' => WhatsAppInteractive::asText($interactive),
            'interactive' => $interactive,
            'client_id' => $clientId !== null && $clientId !== '' ? $clientId : 'form-'.$record->id,
        ], $actor);
        $sent = in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true);
        $record->forceFill([
            'message_id' => PrefixedId::decode(Message::ID_PREFIX, $result['message_id']),
            'status' => $sent ? ChatFormSend::SENT : ChatFormSend::FAILED,
        ])->save();
        if ($result['status'] === DispatchResult::DENIED) {
            throw new ChatFormFailed(__('El formulario no salió: :reason', ['reason' => (string) $result['reason']]), 'send');
        }
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'chat_form', $actor, [
            'kind' => $kind, 'status' => $sent ? 'sent' : 'deferred', 'name' => $built['name'], 'send' => $record->publicId(),
        ]);

        return [
            'status' => $result['status'], 'send_id' => $record->publicId(), 'message_id' => $result['message_id'],
            'until' => $result['until'], 'reason' => $result['reason'],
        ];
    }

    /**
     * @return array{json: array<string, mixed>, data: array<string, mixed>, screen_data: array<string, mixed>, source_id: string, name: string}
     *
     * @throws ChatFormFailed
     */
    private function build(Workspace $workspace, Conversation $conversation, string $kind, string $sourceId): array
    {
        $gone = new ChatFormFailed(__('Eso ya no está disponible. Elige otro.'), 'source');
        if ($kind === 'booking') {
            $id = PrefixedId::decode(BookingService::ID_PREFIX, $sourceId);
            $service = $id !== null ? BookingService::query()->where('workspace_id', $workspace->id)->find($id) : null;
            $decision = $service !== null ? $this->rules->decide($workspace, $service, Contact::query()->find($conversation->contact_id), 'chat', 'chat') : null;
            if ($service === null || $decision === null || ! $decision->allowed) {
                throw $gone;
            }
            // Lo que se paga antes empieza cuando ya se acabó el tiempo para pagar (0.79.0).
            $after = $decision->payment === 'before' ? CarbonImmutable::now()->addMinutes($decision->holdMinutes) : null;
            $starts = $this->slots->find($workspace, $service, null, 'any', null, null, ChatForms::SLOT_MAX, ChatForms::SLOTS_PER_DAY, after: $after);
            if ($starts === []) {
                throw new ChatFormFailed(__('No hay horarios libres para :service en los próximos días.', ['service' => (string) $service->name]), 'slots');
            }
            $slots = array_map(fn (CarbonImmutable $s) => ['id' => (string) $s->getTimestamp(), 'title' => ChatSlots::title($workspace, $s)], $starts);

            return [
                'json' => FlowJson::booking(),
                'data' => ['service_id' => $service->id, 'service' => (string) $service->name, 'slots' => array_column($slots, 'id')],
                'screen_data' => FlowJson::bookingData(ChatForms::bookingName($service, $decision), $slots),
                'source_id' => $service->id,
                'name' => (string) $service->name,
            ];
        }
        if ($kind === 'quote') {
            $id = PrefixedId::decode(QuoteCalculator::ID_PREFIX, $sourceId);
            $calculator = $id !== null ? QuoteCalculator::query()->where('workspace_id', $workspace->id)->where('status', 'active')->find($id) : null;
            if ($calculator === null) {
                throw $gone;
            }
            $built = FlowJson::quote($calculator) ?? throw new ChatFormFailed(__('Ese cotizador tiene demasiadas preguntas para un formulario de WhatsApp.'), 'too_long');

            return [
                'json' => $built['json'],
                'data' => ['title' => (string) $calculator->name, 'fields' => $built['fields']],
                'screen_data' => [],
                'source_id' => $calculator->id,
                'name' => (string) $calculator->name,
            ];
        }
        $id = PrefixedId::decode(LeadQualificationSet::ID_PREFIX, $sourceId);
        $set = $id !== null ? LeadQualificationSet::query()->where('workspace_id', $workspace->id)->where('active', true)->find($id) : null;
        if ($set === null) {
            throw $gone;
        }
        $built = FlowJson::qualify($set) ?? throw new ChatFormFailed(__('Esas preguntas no caben en un formulario de WhatsApp.'), 'too_long');

        return [
            'json' => $built['json'],
            'data' => ['title' => (string) $set->name, 'fields' => $built['fields']],
            'screen_data' => [],
            'source_id' => $set->id,
            'name' => (string) $set->name,
        ];
    }
}
