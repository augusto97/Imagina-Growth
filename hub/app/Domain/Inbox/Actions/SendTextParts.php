<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\LongText;

/**
 * Lo que no cabe en un mensaje del canal sale en varios seguidos (0.84.0, modulos.md M11): Instagram deja 999 bytes, Messenger
 * 2.000 letras y el pie de una foto o un PDF en WhatsApp, 1.024. Un audio no lleva pie, y Messenger e Instagram no juntan
 * archivo y texto.
 *
 * Cada parte es su propio mensaje, para que el chat muestre lo mismo que ve la persona: salen en orden (`ChatOrder`) y, si una
 * no sale, se ve cuál y se vuelve a enviar solo esa. La clave de cada una es la del primero con su número: repetir el envío
 * manda solo las que falten.
 */
final class SendTextParts
{
    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly DriverRegistry $drivers) {}

    /**
     * El texto del primer mensaje y lo que sale después.
     *
     * @param  string|null  $file  el tipo de archivo si va con uno: el texto es su pie, o '' si no cabe y va aparte
     * @return array{0: string, 1: list<string>}
     */
    public function split(?ChannelAccount $account, string $text, ?string $file = null): array
    {
        $caps = $account !== null ? $this->drivers->capabilitiesOf($account) : null;
        $parts = $caps !== null ? LongText::parts($text, $caps->maxText, $caps->textBytes) : [trim($text)];
        $caption = $file === 'audio' ? 0 : $caps?->maxCaption;
        if ($file !== null && $parts[0] !== '' && (count($parts) > 1 || ($caption !== null && mb_strlen($parts[0]) > $caption))) {
            return ['', $parts];
        }

        return [$parts[0], array_slice($parts, 1)];
    }

    /**
     * Manda lo que va después del primero. Si una parte no puede salir, las siguientes tampoco.
     *
     * @param  string  $firstId  el primero, ya anotado en el chat
     * @param  list<string>  $parts
     * @return DispatchResult|null por qué se detuvo, o null si salieron todas
     */
    public function handle(Conversation $conversation, string $firstId, array $parts, string $actor, bool $humanAgent = false): ?DispatchResult
    {
        if ($parts === []) {
            return null;
        }
        $first = Message::query()->findOrFail($firstId);
        $agent = ((array) $first->payload)['ai_agent'] ?? null;
        // Desde cuándo esperaba el cliente: si falla una parte, sigue esperando desde entonces.
        $noted = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('message_id', $first->publicId())->first();
        foreach ($parts as $n => $text) {
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                $conversation->workspace_id, $conversation->contact_id, $first->channel, $first->kind, $first->source_type,
                sourceId: $conversation->id, context: ['text' => $text], idempotencyKey: $first->idempotency_key.':'.($n + 2),
                channelAccountId: $first->channel_account_id, humanAgent: $humanAgent,
            ));
            if (! $result->sent()) {
                return $result;
            }
            $message = $result->status === DispatchResult::QUEUED ? Message::query()->find($result->messageId) : null;
            if ($message === null) {
                continue; // ya había salido
            }
            $message->forceFill(['conversation_id' => $conversation->id] + ($agent !== null ? ['payload' => [...(array) $message->payload, 'ai_agent' => $agent]] : []))->save();
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', $actor,
                ['message' => $message->publicId(), 'type' => 'text'] + array_intersect_key($noted->data ?? [], ['waiting' => true]));
            Undelivered::check($message->id);
        }

        return null;
    }
}
