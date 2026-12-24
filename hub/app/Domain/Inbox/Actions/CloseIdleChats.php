<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Outcomes\OutcomeFacts;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpSchedule;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Intelligence\Ai\Agent\Support\OpenPromises;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Cierre por inactividad (0.47.0, `ServiceLevel` `idle`, modulos.md M11): un chat abierto en el que le respondimos al
 * cliente (`awaiting_since` vacío) y el cliente no volvió a escribir.
 *
 * 1. Con `remind`, a las `remind_hours` de nuestro último mensaje sale «¿Sigues ahí?» (el texto propio o el de fábrica)
 *    con la clave `auto:idle:{chat}:{último saliente}`: el despachador nunca lo manda dos veces. Siempre de día en la hora
 *    de la persona (0.84.0, `FollowUpSchedule::daytime`): si le toca de noche, sale a las 8:00. `idle_reminded_at` queda
 *    con la hora aunque el despachador no pueda mandarlo (fuera de la ventana de 24 horas, por ejemplo): así no se
 *    reintenta y el cierre sigue su curso.
 * 2. A las `close_hours` del recordatorio (o de nuestro último mensaje, sin recordatorio) el chat se cierra con el actor
 *    `system` y el motivo `idle`: sin encuesta (`ChatRating::due` no pregunta en un cierre del sistema).
 *
 * Si el cliente escribe, `awaiting_since` se llena y el chat sale de la búsqueda; al responderle, el ciclo empieza otra
 * vez (el recordatorio cuenta solo si es posterior al último entrante). Solo `ServiceLevel::IDLE_CHANNELS` y solo
 * clientes (`ContactRelationship::alerts`): a la familia y a los proveedores no se les pregunta nada.
 *
 * Mientras al chat le quede un seguimiento automático por salir (0.73.0, `AgentFollowUp::pending`), espera: ni pregunta
 * «¿Sigues ahí?» encima ni lo cierra. El plazo empieza a contar desde el último seguimiento.
 *
 * Tampoco toca (0.78.0) lo que alguien del equipo dejó para después: un chat «En espera», con un mensaje programado o con
 * un «Recuérdame» pendiente. Ni (0.87.0) uno en el que la IA quedó de confirmarle algo (`OpenPromises`).
 */
final class CloseIdleChats
{
    public function __construct(
        private readonly MessageDispatcher $dispatcher,
        private readonly UpdateConversation $update,
    ) {}

    /** @return array{reminded: int, closed: int} */
    public function handle(Workspace $workspace, int $limit = 500): array
    {
        $idle = ServiceLevel::of($workspace)['idle'];
        $counts = ['reminded' => 0, 'closed' => 0];
        if (! $idle['enabled']) {
            return $counts;
        }
        $now = now();
        $first = $idle['remind'] ? min($idle['remind_hours'], $idle['close_hours']) : $idle['close_hours'];
        $accounts = ChannelAccount::query()->whereIn('channel', ServiceLevel::IDLE_CHANNELS)->pluck('channel', 'id')
            ->map(fn ($c) => $c instanceof Channel ? $c : Channel::from((string) $c));
        if ($accounts->isEmpty()) {
            return $counts;
        }
        // Lo que la IA le prometió y todavía no le dice (0.87.0): la respuesta del equipo o la novedad de un pedido.
        $candidates = OpenPromises::without(Conversation::query(), $workspace->id)->where('status', 'open')->whereNull('awaiting_since')
            ->whereNotNull('last_outbound_at')->where('last_outbound_at', '<=', $now->copy()->subHours($first))
            ->whereIn('channel_account_id', $accounts->keys()->all())->whereNotNull('contact_id')
            // Una acción en curso (0.79.0) termina sola si no le responden.
            ->where(fn ($q) => $q->whereNull('ai_hold')->orWhere('ai_hold', '<>', 'task'))
            // Alguien del equipo dejó algo para después (0.78.0): un mensaje programado, o un «Recuérdame» que no ha llegado o
            // acaba de llegar. En SQL, para que no ocupen el cupo de la tanda.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('inbox_scheduled_messages as s')->whereColumn('s.conversation_id', 'conversations.id')
                ->where('s.workspace_id', $workspace->id)->whereIn('s.status', ['scheduled', 'sending']))
            // O acaba de escribir y todavía lo puede deshacer (0.88.0).
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('inbox_held_sends as h')->whereColumn('h.conversation_id', 'conversations.id')
                ->where('h.workspace_id', $workspace->id)->whereIn('h.status', ['held', 'releasing']))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('inbox_reminders as r')->whereColumn('r.conversation_id', 'conversations.id')->where('r.workspace_id', $workspace->id)
                ->where(fn ($q) => $q->where('r.status', 'pending')->orWhere(fn ($q) => $q->where('r.status', 'done')->where('r.fired_at', '>', $now->copy()->subHours($first)))))
            ->orderBy('last_outbound_at')->limit($limit)->get();
        $contacts = Contact::query()->whereIn('id', $candidates->pluck('contact_id')->unique()->all())->get(['id', 'relationship', 'country', 'timezone'])->keyBy('id');

        $agent = AgentConfig::published($workspace->id);
        $follows = AgentFollowUp::enabled($agent);

        foreach ($candidates as $conversation) {
            $channel = $accounts->get($conversation->channel_account_id);
            $contact = $contacts->get($conversation->contact_id);
            if ($channel === null || ! ContactRelationship::alerts($contact?->getAttribute('relationship'))) {
                continue;
            }
            try {
                if ($follows && AgentFollowUp::pending($workspace, $agent, $conversation, $now)) {
                    continue;
                }
                $step = $this->step($workspace, $conversation, $contact, $idle, $channel, CarbonImmutable::instance($now));
                if ($step !== null) {
                    $counts[$step]++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $counts;
    }

    /**
     * @param  array{remind: bool, remind_hours: int, close_hours: int, text: string|null}  $idle
     * @return 'reminded'|'closed'|null
     */
    private function step(Workspace $workspace, Conversation $conversation, ?Contact $contact, array $idle, Channel $channel, CarbonImmutable $now): ?string
    {
        $lastOut = $conversation->last_outbound_at;
        if ($lastOut === null) {
            return null;
        }
        $remindedAt = $conversation->idle_reminded_at;
        $lastIn = $conversation->last_inbound_at;
        // El recordatorio vale para este ciclo si es posterior a lo último que escribió el cliente.
        $reminded = $remindedAt !== null && ($lastIn === null || $remindedAt->greaterThanOrEqualTo($lastIn));

        if ($idle['remind'] && ! $reminded) {
            // Con 12 horas, lo contestado a las 15:30 preguntaba a las 3:30 de la mañana.
            $tz = FollowUpPlan::timezone($workspace, $contact);
            $due = FollowUpSchedule::daytime(CarbonImmutable::instance($lastOut)->addHours($idle['remind_hours']), $tz);
            if ($now->lessThan($due) || ! FollowUpSchedule::daytime($now, $tz)->equalTo($now)) {
                return null;
            }
            $this->remind($workspace, $conversation, $idle, $channel, $lastOut);

            return 'reminded';
        }
        $reference = $reminded && $remindedAt->greaterThan($lastOut) ? $remindedAt : $lastOut;
        if ($reference->greaterThan($now->subHours($idle['close_hours']))) {
            return null;
        }
        $this->update->status($conversation, 'closed', 'system', ['reason' => 'idle'], OutcomeFacts::whenIdle($workspace, $conversation));

        return 'closed';
    }

    /** @param array{text: string|null} $idle */
    private function remind(Workspace $workspace, Conversation $conversation, array $idle, Channel $channel, CarbonInterface $lastOut): void
    {
        // Primero la marca: si el envío falla a medias, el siguiente paso no vuelve a preguntar.
        $conversation->forceFill(['idle_reminded_at' => now()])->save();
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            $workspace->id, (string) $conversation->contact_id, $channel, MessageKind::Service, 'inbox',
            sourceId: $conversation->id, context: ['text' => ServiceLevel::idleText($idle)],
            idempotencyKey: AutoReply::KEY_PREFIX.'idle:'.$conversation->id.':'.$lastOut->getTimestamp(),
            channelAccountId: $conversation->channel_account_id,
        ));
        if (! $result->sent() || $result->messageId === null) {
            return;
        }
        Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
        $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now()])->save();
        ConversationEvent::record($workspace->id, $conversation->id, 'message', AutoReply::ACTOR, [
            'message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text', 'auto' => 'idle',
        ]);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
    }
}
