<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use InvalidArgumentException;

/**
 * «Responder en el chat» (0.53.0, modulos.md M09): contesta en la conversación donde la persona acaba de escribir
 * (Instagram, Messenger, WhatsApp o el chat de la web), como un mensaje de **servicio** sin plantilla. Sirve para
 * agradecer una mención en una historia o responder el toque de una pregunta sugerida.
 *
 * - **El chat:** el número o la página del evento que disparó el flujo (`channel_account_id` del disparador o del último
 *   evento esperado); si no lo trae, el chat más reciente de la persona. Solo con la ventana de 24 h abierta
 *   (`window_expires_at`; el chat de la web no tiene ventana): sin chat abierto, o con una acción del equipo en curso en
 *   él (0.79.0), sigue por «falló».
 * - **El texto:** hasta `TEXT_MAX`, con `{{ contacto.nombre }}` y los datos de la tienda (`QuickReplyContent`, nunca
 *   correo ni teléfono).
 * - Pasa por `SendPolicy` y el despachador como cualquier mensaje, con la clave del paso (un reintento no duplica). No
 *   cuenta como respuesta de una persona: no toca `awaiting_since` ni pausa la IA. El grupo de control y las pruebas no
 *   mandan nada.
 */
final class ChatReplyHandler implements NodeHandler
{
    public const TEXT_MAX = 1000;

    /** Los canales donde se puede contestar en el chat. */
    public const CHANNELS = [Channel::WhatsApp, Channel::Messenger, Channel::Instagram, Channel::Web];

    public function __construct(private readonly QuickReplyContent $content, private readonly MessageDispatcher $dispatcher) {}

    public function handle(RunState $state, array $node): Outcome
    {
        if ($state->isHoldout()) {
            return Outcome::next(record: 'skipped_holdout');
        }
        $body = trim((string) ($node['config']['text'] ?? ''));
        if ($body === '') {
            return Outcome::next('failed', 'failed', ['reason' => 'no_text'], fallback: true);
        }
        try {
            $text = mb_substr($this->content->render($state->workspace, $state->contact, $body), 0, self::TEXT_MAX);
        } catch (InvalidArgumentException) {
            return Outcome::next('failed', 'failed', ['reason' => 'template'], fallback: true);
        }
        if ($text === '') {
            return Outcome::next('failed', 'failed', ['reason' => 'no_text'], fallback: true);
        }
        if ($state->isTest()) {
            return Outcome::next(details: ['test' => true]);
        }
        $conversation = $this->conversation($state);
        if ($conversation === null) {
            return Outcome::next('failed', 'failed', ['reason' => 'no_open_chat'], fallback: true);
        }
        // Corre una acción que inició el equipo (0.79.0): lo que escribe la persona es para ella, y no recibe dos respuestas.
        if ($conversation->ai_hold === 'task') {
            return Outcome::next('failed', 'failed', ['reason' => 'chat_busy'], fallback: true);
        }
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        if ($account === null || ! $account->channel instanceof Channel) {
            return Outcome::next('failed', 'failed', ['reason' => 'no_open_chat'], fallback: true);
        }
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            $state->workspace->id, $state->run->contact_id, $account->channel, MessageKind::Service, 'flow',
            sourceId: $state->flow->id, context: ['text' => $text], idempotencyKey: $state->idempotencyKey($node['id']),
            channelAccountId: $account->id, flowId: $state->flow->id,
        ));
        if ($result->status === DispatchResult::QUEUED && $result->messageId !== null) {
            Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
            $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now()])->save();
            ConversationEvent::record($state->workspace->id, $conversation->id, 'message', 'flow', [
                'message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text', 'flow' => $state->flow->publicId(),
            ]);
            event(new InboxUpdated($state->workspace->id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
        }

        return match ($result->status) {
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => Outcome::next(record: 'sent', details: ['message_id' => $result->messageId, 'channel' => $account->channel->value]),
            DispatchResult::DEFERRED => Outcome::deferred($result->until ?? $state->now->addHour(), (string) $result->reason),
            default => Outcome::next('failed', 'denied', ['reason' => $result->reason, 'channel' => $account->channel->value], fallback: true),
        };
    }

    /** El chat abierto donde contestar: el del evento que trajo a la persona aquí o el más reciente. */
    private function conversation(RunState $state): ?Conversation
    {
        $context = (array) ($state->run->context ?? []);
        $raw = $context['last_event']['props']['channel_account_id'] ?? $context['props']['channel_account_id'] ?? null;
        $accountId = is_string($raw) ? PrefixedId::decode(ChannelAccount::ID_PREFIX, $raw) : null;
        $channels = array_map(fn (Channel $c) => $c->value, self::CHANNELS);
        $query = Conversation::query()->where('contact_id', $state->run->contact_id)
            ->whereIn('channel_account_id', ChannelAccount::query()->select('id')->whereIn('channel', $channels)->whereIn('status', ChannelAccount::CONNECTED))
            ->when($accountId !== null, fn ($q) => $q->where('channel_account_id', $accountId))
            ->orderByDesc('last_inbound_at');
        foreach ($query->limit(5)->get() as $conversation) {
            $account = ChannelAccount::query()->find($conversation->channel_account_id);
            $noWindow = $account?->channel instanceof Channel && $account->channel->hasNoWindow();
            if ($noWindow || ($conversation->window_expires_at !== null && $conversation->window_expires_at->isFuture())) {
                return $conversation;
            }
        }

        return null;
    }
}
