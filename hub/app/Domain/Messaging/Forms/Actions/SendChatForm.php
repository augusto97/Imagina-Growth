<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Actions;

use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageTexts;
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
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Manda un formulario de WhatsApp en un chat (0.52.0, modulos.md M11): agendar una cita de un servicio, cotizar con un
 * cotizador o responder las preguntas para calificar. Lo pide una persona desde la bandeja o el paso de una automatización
 * (0.81.0); la IA nunca lo manda.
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
        ['record' => $record, 'interactive' => $interactive, 'name' => $name] = $this->prepare($conversation, $kind, $sourceId, $actor);

        $result = $this->send->handle($conversation, [
            'type' => 'form',
            'text' => WhatsAppInteractive::asText($interactive),
            'interactive' => $interactive,
            'client_id' => $clientId !== null && $clientId !== '' ? $clientId : 'form-'.$record->id,
        ], $actor);
        self::settle($record, $conversation, $name, $actor, $result['status'], PrefixedId::decode(Message::ID_PREFIX, $result['message_id']));
        if ($result['status'] === DispatchResult::DENIED) {
            throw new ChatFormFailed(__('El formulario no salió: :reason', ['reason' => (string) $result['reason']]), 'send');
        }

        return [
            'status' => $result['status'], 'send_id' => $record->publicId(), 'message_id' => $result['message_id'],
            'until' => $result['until'], 'reason' => $result['reason'],
        ];
    }

    /**
     * Comprueba que se puede, publica el formulario y deja el mensaje listo con su envío registrado. Quien llama lo manda y
     * cierra el envío con `settle`: la bandeja (`handle`) o el paso de una automatización (`ChatReplyHandler`, 0.81.0).
     *
     * @param  string  $actor  la persona del equipo, `ai` o `flow`
     * @return array{record: ChatFormSend, interactive: array<string, mixed>, name: string}
     *
     * @throws ChatFormFailed
     */
    public function prepare(Conversation $conversation, string $kind, string $sourceId, string $actor): array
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

        $built = $kind === 'booking' ? $this->booking($workspace, $conversation, $sourceId) : ChatForms::built($workspace, $kind, $sourceId) + ['screen_data' => []];
        $form = $this->publish->handle($account, $kind, $kind === 'booking' ? null : $built['source_id'], $built['json']);

        $record = ChatFormSend::query()->create([
            'workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'wa_form_id' => $form->id, 'kind' => $kind, 'source_id' => $built['source_id'], 'data' => $built['data'],
            'status' => ChatFormSend::SENT, 'actor' => match ($actor) {
                'ai' => 'ai', 'flow' => 'auto', default => 'team',
            }, 'created_by' => in_array($actor, ['ai', 'flow'], true) ? null : $actor,
        ]);
        $interactive = WhatsAppInteractive::flow(
            __(self::BODIES[$kind], ['service' => $built['name']]),
            __(self::CTAS[$kind]),
            (string) $form->meta_flow_id,
            $record->publicId(),
            FlowJson::SCREEN,
            $built['screen_data'],
        );

        return ['record' => $record, 'interactive' => $interactive, 'name' => $built['name']];
    }

    /** Anota en qué quedó el envío y, si no se negó, lo deja en la historia del chat. */
    public static function settle(ChatFormSend $record, Conversation $conversation, string $name, string $actor, string $status, ?string $messageId): void
    {
        $sent = in_array($status, [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true);
        $record->forceFill(['message_id' => $messageId, 'status' => $sent ? ChatFormSend::SENT : ChatFormSend::FAILED])->save();
        if ($status !== DispatchResult::DENIED) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'chat_form', $actor, [
                'kind' => $record->kind, 'status' => $sent ? 'sent' : 'deferred', 'name' => $name, 'send' => $record->publicId(),
            ]);
        }
    }

    /**
     * @return array{json: array<string, mixed>, data: array<string, mixed>, screen_data: array<string, mixed>, source_id: string, name: string}
     *
     * @throws ChatFormFailed
     */
    private function booking(Workspace $workspace, Conversation $conversation, string $sourceId): array
    {
        $id = PrefixedId::decode(BookingService::ID_PREFIX, $sourceId);
        $service = $id !== null ? BookingService::query()->where('workspace_id', $workspace->id)->find($id) : null;
        $decision = $service !== null ? $this->rules->decide($workspace, $service, Contact::query()->find($conversation->contact_id), 'chat', 'chat') : null;
        if ($service === null || $decision === null || ! $decision->allowed) {
            throw new ChatFormFailed(__('Eso ya no está disponible. Elige otro.'), 'source');
        }
        // Lo que se paga antes empieza cuando ya se acabó el tiempo para pagar (0.79.0).
        $after = $decision->payment === 'before' ? CarbonImmutable::now()->addMinutes($decision->holdMinutes) : null;
        $starts = $this->slots->find($workspace, $service, null, 'any', null, null, ChatForms::SLOT_MAX, ChatForms::SLOTS_PER_DAY, after: $after, until: $decision->bookableUntil());
        if ($starts === []) {
            // Con un paquete (0.83.0) puede ser porque vence antes: quien lo manda lo sabe.
            $package = $this->slots->tooLate($workspace, $service, $decision) !== null ? $decision->lastPackage() : null;
            throw new ChatFormFailed($package?->expires_at !== null ? __('Su paquete vence el :date y no hay horarios libres antes.', ['date' => PackageTexts::date($workspace, $package->expires_at)])
                : __('No hay horarios libres para :service en los próximos días.', ['service' => (string) $service->name]), 'slots');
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
}
