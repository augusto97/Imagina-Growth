<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Listeners;

use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\PushInboundMessage;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Jobs\WatchUnansweredChat;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\ChatRating;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Cada entrante en la bandeja (M11): no leídos, reabre el ciclo si estaba
 * cerrada, intención del mensaje, adjuntos (y su descarga, `StoreInboundMedia`), asignación automática, aviso en
 * tiempo real, push a quien la atiende o, sin dueño, a quien escucha todos los chats (`PushInboundMessage`) y el
 * agente de IA (cola `ai`). Si la IA no va a responder, la bienvenida o la ausencia (0.32.0, `AutoReply`).
 *
 * La IA (0.8.0, `AgentAttention`): el chat toma el modo de los ajustes del agente (a todos o solo a contactos nuevos)
 * salvo que una persona lo haya elegido, el equipo esté escribiendo o la IA lo haya pasado a alguien; y el agente se
 * despierta cuando le toca: en unos segundos, cuando se cumple la espera a que el equipo responda, o nunca si atiende
 * solo fuera del horario y es horario del equipo.
 *
 * Atención medible (0.47.0): la respuesta a la encuesta de satisfacción se guarda y no reabre el chat (`ChatRating`), y
 * el primer mensaje sin respuesta programa la revisión del tiempo de respuesta (`WatchResponseTime`).
 *
 * Corre dentro del webhook de Meta, así que la intención sale de las palabras
 * clave (`HeuristicInboundClassifier`, sin llamar al modelo): sirve para las reglas
 * de asignación. Después, `ClassifyInboundMessage` (en cola) la afina con IA.
 */
final class OnInboundMessage
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly HeuristicInboundClassifier $classifier,
        private readonly AssignConversation $assign,
        private readonly EndChatTask $endTask,
    ) {}

    public function handle(InboundMessageReceived $event): void
    {
        if ($event->conversationId === null) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $conversation = Conversation::query()->find($event->conversationId);
            $message = Message::query()->find($event->messageId);
            if ($conversation === null || $message === null) {
                return;
            }
            // La respuesta a «¿Cómo te atendimos?» (0.47.0, `ChatRating`) no reabre el chat ni despierta a la IA.
            if (ChatRating::reply($workspace, $conversation, $message)) {
                return;
            }
            $payload = (array) $message->payload;
            $text = (string) ($payload['text'] ?? '');
            $now = now();
            // Chat de la web por encima de sus topes (0.67.0, B2, `WebChatGuard`): sin IA y, si el sitio recibe más chats
            // nuevos de lo normal, sin avisos push al equipo. El chat entra igual y lo atiende una persona.
            $noAi = ($payload['no_ai'] ?? false) === true;
            $quiet = ($payload['quiet'] ?? false) === true;
            // Messenger e Instagram en `standby` (0.69.9): otra app controla el chat en Meta y no deja enviar. El equipo lo
            // ve y recibe el aviso, pero no sale la bienvenida ni la ausencia, y no corre el reloj de respuesta.
            $standby = ($payload['standby'] ?? false) === true;
            // Un número en pausa, con error o que Meta todavía reconecta (0.75.0): el mensaje entra y el equipo lo ve, pero no sale
            // nada automático. Si está reconectando, el agente sí queda esperando a que vuelva (`RunConversationAgent`).
            $account = ChannelAccount::query()->find($conversation->channel_account_id);
            $held = $account !== null && ! $account->acceptsSends();
            // El ciclo sigue abierto si empezó y no se cerró. El estado no sirve para saberlo: quien guarda el mensaje
            // (InboundHandler) ya dejó la conversación en `open`; el cierre deja `resolved_at`.
            $wasOpen = $conversation->getAttribute('opened_at') !== null && $conversation->resolved_at === null;
            // Ya esperaba respuesta (una ráfaga del cliente): la bienvenida o la ausencia sale solo con el primero.
            $wasAwaiting = $wasOpen && $conversation->getAttribute('awaiting_since') !== null;

            $contact = Contact::query()->find($conversation->contact_id);
            // Qué significa el contacto para el negocio (0.11.0: también los tipos propios): asignación y avisos, y la IA.
            $relation = ContactRelationship::contactFlags($contact);
            $classified = $event->optedOutByKeyword || $text === '' ? null
                : $this->classifier->classify($workspace->id, $text, ClassificationContext::for($conversation, $contact, $message->id));
            $intent = $event->optedOutByKeyword ? 'optout' : $classified?->intent;
            $conversation->forceFill([
                'unread_count' => (int) $conversation->unread_count + 1,
                'last_message_at' => $now,
                'status' => 'open',
                'intent' => $intent ?? $conversation->intent,
                // La confianza la pone la clasificación con contexto (ClassifyInboundMessage, cola `ai:live`): la de palabras
                // del webhook sirve para las reglas de asignación, no para crear leads.
                'intent_confidence' => null,
                // «Sí, quiero» o «No, gracias» al pedir permiso (0.73.0): lo contesta `TeamOptInInbound`, no espera a nadie.
                'awaiting_since' => $conversation->getAttribute('awaiting_since') ?? (TeamOptIn::parse($payload['button_payload'] ?? null) !== null ? null : $now),
            ]);
            if (! $wasOpen) {
                // Un ciclo nuevo vuelve a decidir qué agente atiende (0.23.0, `AgentRouter`).
                $conversation->forceFill(['opened_at' => $now, 'resolved_at' => null, 'first_response_seconds' => null, 'ai_routed_at' => null]);
            }
            // Con una acción del chat en curso (0.79.0) la respuesta es para ella (`ChatTaskInbound`): sin push ni reloj de respuesta
            // por cada mensaje, y sin bienvenida ni ausencia. La baja la termina.
            if ($event->optedOutByKeyword) {
                $this->endTask->inChat($conversation, 'opt_out');
            }
            $settings = AgentSettings::current($workspace->id);
            $resumed = AgentAttention::refresh($conversation, $contact, $settings, ! $wasOpen);
            $busy = $conversation->ai_hold === 'task';
            $conversation->save();
            if (! $wasOpen) {
                ConversationEvent::record($workspace->id, $conversation->id, 'opened', 'system');
            }
            if ($resumed) {
                ConversationEvent::record($workspace->id, $conversation->id, 'ai_mode', 'system', ['mode' => $conversation->ai_mode, 'reason' => 'resumed']);
            }
            if (is_array($payload['media'] ?? null) && (in_array($payload['type'] ?? '', ['image', 'audio', 'video', 'document', 'sticker'], true)
                // Lo que se compartió en Instagram o Messenger (0.71.1): una publicación, un reel o una historia se intentan
                // bajar para verlos en el chat; si no son una foto o un video, queda el enlace (`StoreInboundMedia::SHARED`).
                || (in_array($payload['type'] ?? '', StoreInboundMedia::SHARED, true) && is_string($payload['media']['url'] ?? null)))) {
                $attachment = MessageAttachment::query()->create([
                    'workspace_id' => $workspace->id, 'message_id' => $message->id, 'kind' => (string) $payload['type'],
                    'mime' => $payload['media']['mime'] ?? null, 'provider_media_id' => $payload['media']['id'] ?? null,
                    'caption' => $text !== '' ? $text : null, 'created_at' => $now,
                ]);
                // Escucha y ve (0.16.0): la nota de voz se transcribe y la foto o el PDF se describe después de bajarlos; el
                // estado queda `pending` desde ya, así la bandeja dice «Transcribiendo…» y el agente espera.
                MediaUnderstanding::expect($message, $attachment);
                // El archivo se descarga aparte (0.9.0): las URL de los proveedores caducan.
                StoreInboundMedia::dispatch($workspace->id, $attachment->id);
            }

            // Familia, amigos, equipo y proveedores (ContactRelationship) y los tipos propios sin esas opciones: sin
            // asignación automática ni aviso al equipo (`alerts`), y el agente de ventas no les responde (`ai`). Un mensaje
            // que suena personal tampoco despierta al agente.
            // «Recuérdame» (0.32.0, C7): el cliente escribió primero; los recordatorios que lo pedían se cancelan.
            ChatReminders::cancelOnReply($conversation);
            // Un chat que vuelve (estaba cerrado) puede repartirse otra vez si su persona no está (0.39.0, `reopen_offline`).
            $assignee = $relation['alerts'] ? $this->assign->auto($conversation, [], ! $wasOpen) : null;
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'inbound', $assignee));
            if ($relation['alerts'] && ! $quiet && ! $busy) {
                PushInboundMessage::dispatch($workspace->id, $conversation->id)->afterCommit();
                // Tiempo de respuesta (0.47.0, `ServiceLevel`): desde el primer mensaje sin respuesta.
                if (! $wasAwaiting && ! $standby && ! $held) {
                    WatchResponseTime::schedule($workspace, $conversation, $settings);
                }
            }
            $aiMay = $relation['ai'] && ! $noAi && ! $held && ! in_array($intent, ['optout', 'personal'], true);
            $delay = $aiMay ? AgentAttention::delay($conversation, $settings, $workspace) : null;
            if ($delay !== null) {
                RunConversationAgent::dispatch($workspace->id, $conversation->id, $message->id)->delay($delay);
                // «La IA no respondió» (0.16.0): si en un rato el cliente sigue sin respuesta, avisa al equipo.
                if ($relation['alerts']) {
                    WatchUnansweredChat::schedule($conversation, $message, $delay);
                }
            } elseif ($aiMay && ($closing = AgentAttention::atClosing($conversation, $settings, $workspace)) !== null) {
                // «Solo fuera de tu horario» (0.78.0): en horario atiende el equipo; lo que quede sin responder, la IA al cerrar.
                RunConversationAgent::atClosing($conversation, $message, $closing);
                if ($relation['alerts']) {
                    WatchUnansweredChat::schedule($conversation, $message, (int) ceil(now()->diffInSeconds($closing, false)));
                }
            }
            // Bienvenida y ausencia sin IA (0.32.0, C10): si la IA no va a responder, el cliente sabe cuándo le responden.
            if ($relation['alerts'] && ! $busy && ! $wasAwaiting && ! $standby && ($account === null || $account->isActive()) && ! in_array($intent, ['optout', 'personal'], true)) {
                $kind = AutoReply::due($workspace, $conversation, $settings, $delay);
                if ($kind !== null) {
                    SendAutoReply::dispatch($workspace->id, $conversation->id, $message->id, $kind);
                }
            }
        });
    }
}
