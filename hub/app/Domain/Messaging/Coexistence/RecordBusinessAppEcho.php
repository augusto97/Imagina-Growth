<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Coexistence;

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Messaging\Channels\Data\BusinessAppMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Log;

/**
 * Lo que el negocio escribe desde la app de WhatsApp Business del celular (`smb_message_echoes`, coexistencia) o, con
 * Imagina Whats (0.8.1), desde la app de WhatsApp, WhatsApp Web o Imagina Whats: aparece en la conversación de la
 * bandeja como saliente «Desde la app de WhatsApp» y cuenta como respuesta de una persona.
 *
 * - Con `$onlyExisting` (Imagina Whats) solo entra a una conversación que ya existe: así los envíos automáticos de
 *   Imagina Whats (flujos, goteos) no llenan la bandeja de chats nuevos.
 * - Cuenta con la hora del mensaje, no con la de llegada: uno que llega tarde (la sincronización por API) no marca
 *   como respondido lo que el cliente escribió después ni pausa la IA si la pausa ya habría terminado.
 *
 * - No pasa por `MessageDispatcher` (ya salió), no gasta cupos de frecuencia y no se cobra (BusinessAppMessages).
 * - La conversación deja de esperar respuesta (`awaiting_since`, así «Hoy» no la muestra pendiente), sus no leídos
 *   quedan en 0 y, si es la primera respuesta del ciclo, se mide (`ResponseClock`). La primera respuesta del lead la marca
 *   `FirstResponseListener` (también acepta `business_app`).
 * - Si la IA estaba respondiendo sola, se pausa en ese chat (`UpdateConversation::pauseForTeam`, 0.8.0): no contesta
 *   encima del dueño y vuelve sola tras las horas sin mensajes del equipo de los ajustes del agente.
 * - Un mensaje editado o eliminado en la app cambia el que ya estaba guardado.
 * - Sin teléfono ni BSUID conocido del cliente no hay a quién ligarlo y se ignora.
 */
final class RecordBusinessAppEcho
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly BusinessAppContacts $contacts,
        private readonly UpdateConversation $update,
    ) {}

    public function handle(ChannelAccount $account, BusinessAppMessage $m, bool $onlyExisting = false): ?Message
    {
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return null;
        }

        return $this->current->run($workspace, function () use ($workspace, $account, $m, $onlyExisting): ?Message {
            if ($m->type === 'edit' || $m->type === 'revoke') {
                BusinessAppMessages::amend($m);

                return null;
            }
            if (BusinessAppMessages::known($m->providerMessageId)) {
                return null;  // Meta reintentó el webhook
            }
            $contact = $onlyExisting ? $this->contacts->find($workspace, $m->phone, $m->userId) : ($this->contacts->resolve($workspace, $m->phone, $m->userId)[0] ?? null);
            if ($contact === null) {
                if (! $onlyExisting) {
                    Log::notice('igr.messaging.echo_unmatched', ['account' => $account->id]);
                }

                return null;
            }
            if ($onlyExisting && ! Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->exists()) {
                return null;
            }
            $conversation = OpenChat::for($account, $contact->id);
            $message = BusinessAppMessages::store($workspace, $account, $contact, $conversation, $m, BusinessAppMessages::ECHO);
            if ($message !== null) {
                $this->answered($conversation, $message, $m);
            }

            return $message;
        });
    }

    private function answered(Conversation $c, Message $message, BusinessAppMessage $m): void
    {
        // Responde lo que el cliente había escrito si es de después de su último mensaje.
        $answers = $c->last_inbound_at === null || $m->at->greaterThanOrEqualTo($c->last_inbound_at);
        // Escribir en un chat cerrado empieza un ciclo nuevo y la primera respuesta se cuenta desde que el chat empezó a esperar
        // a una persona, como al responder desde la bandeja (0.76.0, `ResponseClock`).
        $reopened = $answers && ResponseClock::reopen($c, $m->at);
        $first = $answers ? ResponseClock::person($c, BusinessAppMessages::ACTOR, $m->at) : null;
        $c->forceFill([
            'last_outbound_at' => $c->last_outbound_at !== null && $c->last_outbound_at->greaterThan($m->at) ? $c->last_outbound_at : $m->at,
            'last_message_at' => $c->last_message_at !== null && $c->last_message_at->greaterThan($m->at) ? $c->last_message_at : $m->at,
        ]);
        if ($answers) {
            $c->forceFill(['unread_count' => 0, 'awaiting_since' => null]);
        }
        if ($first !== null) {
            $c->forceFill(['first_response_seconds' => $first['seconds']]);
        }
        $c->save();
        if ($reopened) {
            ConversationEvent::record($c->workspace_id, $c->id, 'opened', 'system');
        }
        ConversationEvent::record($c->workspace_id, $c->id, 'message', BusinessAppMessages::ACTOR, ['message' => $message->publicId(), 'type' => $m->type]);
        if ($first !== null) {
            ConversationEvent::record($c->workspace_id, $c->id, 'first_response', BusinessAppMessages::ACTOR, $first);
        }
        // Escribir desde el celular es atender el chat (0.8.0): la IA se pausa y vuelve sola tras las horas sin mensajes
        // del equipo de los ajustes del agente, contadas desde este mensaje.
        if ($answers) {
            $this->update->pauseForTeam($c, BusinessAppMessages::ACTOR, at: $m->at);
            // Si la IA había dejado una sugerencia o pasado el chat porque no sabía, aprende de la respuesta (0.12.0).
            AgentLessons::queueFromTeamReply($c);
        }
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'outbound', $c->assignee_id));
    }
}
