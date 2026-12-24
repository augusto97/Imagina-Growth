<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\LongText;
use Carbon\CarbonImmutable;

/**
 * Lo que no cabe en un mensaje del canal sale en varios seguidos (0.84.0, modulos.md M11): Instagram deja 999 bytes, Messenger
 * 2.000 letras y el pie de una foto o un PDF en WhatsApp, 1.024. Un audio no lleva pie, y Messenger e Instagram no juntan
 * archivo y texto.
 *
 * Cada parte es su propio mensaje, para que el chat muestre lo mismo que ve la persona: salen en orden (`ChatOrder`) y, si una
 * no sale, se ve cuál y se vuelve a enviar solo esa. La clave de cada una es la del primero con su número: repetir el envío
 * manda solo las que falten.
 *
 * El editor dice antes en cuántos saldrá, con la misma cuenta (`features/inbox/textParts.ts`, 0.85.0). Lo que escribe una
 * persona sale en `MAX` como mucho.
 */
final class SendTextParts
{
    /** Los mensajes seguidos de un solo envío de una persona, contando el archivo cuyo texto sale aparte. */
    public const MAX = 5;

    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly DriverRegistry $drivers) {}

    /**
     * El texto del primer mensaje y lo que sale después.
     *
     * @param  string|null  $file  el tipo de archivo si va con uno: el texto es su pie, o '' si no cabe y va aparte
     * @return array{0: string, 1: list<string>}
     */
    public function split(?ChannelAccount $account, string $text, ?string $file = null): array
    {
        return self::cut($this->capabilities($account), $text, $file);
    }

    /** Por qué no sale lo que escribió una persona, si no cabe en `MAX` mensajes: cuántas letras tiene que quitar. */
    public function tooLong(?ChannelAccount $account, string $text, ?string $file = null): ?string
    {
        $over = self::over($this->capabilities($account), $text, $file);

        return $over === 0 ? null : trans_choice('{1} Es muy largo: sobra :n letra. Salen :max mensajes seguidos como mucho.|[2,*] Es muy largo: sobran :n letras. Salen :max mensajes seguidos como mucho.',
            $over, ['n' => Money::number($over), 'max' => self::MAX]);
    }

    /** @return array{0: string, 1: list<string>} */
    public static function cut(?ChannelCapabilities $caps, string $text, ?string $file = null): array
    {
        $parts = $caps !== null ? LongText::parts($text, $caps->maxText, $caps->textBytes) : [trim($text)];
        $caption = $file === 'audio' ? 0 : $caps?->maxCaption;
        if ($file !== null && $parts[0] !== '' && (count($parts) > 1 || ($caption !== null && mb_strlen($parts[0]) > $caption))) {
            return ['', $parts];
        }

        return [$parts[0], array_slice($parts, 1)];
    }

    /** Las letras que sobran si son más de `MAX` mensajes: quitándolas del final, cabe. */
    public static function over(?ChannelCapabilities $caps, string $text, ?string $file = null): int
    {
        if ($caps === null) {
            return 0;
        }
        $last = self::MAX - ($file !== null ? 1 : 0) - 1;
        $rest = LongText::parts($text, $caps->maxText, $caps->textBytes, $last)[$last] ?? '';

        return mb_strlen($rest) - mb_strlen($caps->textBytes ? mb_strcut($rest, 0, $caps->maxText, 'UTF-8') : mb_substr($rest, 0, $caps->maxText));
    }

    /**
     * Manda lo que va después del primero. Si una parte no puede salir, las siguientes tampoco.
     *
     * @param  string  $firstId  el primero, ya anotado en el chat
     * @param  list<string>  $parts
     * @param  CarbonImmutable|null  $clickedAt  la hora del clic, si esperó por si lo deshacían (0.88.0, `HeldSends`)
     * @return array{0: DispatchResult, 1: int}|null por qué se detuvo y cuántas ya habían salido, o null si salieron todas
     */
    public function handle(Conversation $conversation, string $firstId, array $parts, string $actor, bool $humanAgent = false, ?CarbonImmutable $clickedAt = null): ?array
    {
        if ($parts === []) {
            return null;
        }
        $first = Message::query()->findOrFail($firstId);
        $agent = ((array) $first->payload)['ai_agent'] ?? null;
        // Desde cuándo esperaba el cliente: si falla una parte, sigue esperando desde entonces.
        $noted = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('message_id', $first->publicId())->first();
        $stopped = null;
        $new = false;
        foreach ($parts as $n => $text) {
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                $conversation->workspace_id, $conversation->contact_id, $first->channel, $first->kind, $first->source_type,
                sourceId: $conversation->id, context: ['text' => $text], idempotencyKey: $first->idempotency_key.':'.($n + 2),
                channelAccountId: $conversation->channel_account_id, humanAgent: $humanAgent, writtenAt: $clickedAt?->addMilliseconds($n + 1),
            ));
            if (! $result->sent()) {
                $stopped = [$result, $n];
                break;
            }
            $message = $result->status === DispatchResult::QUEUED ? Message::query()->find($result->messageId) : null;
            if ($message === null) {
                continue; // ya había salido
            }
            $new = true;
            $message->forceFill(['conversation_id' => $conversation->id] + ($agent !== null ? ['payload' => [...(array) $message->payload, 'ai_agent' => $agent]] : []))->save();
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', $actor,
                ['message' => $message->publicId(), 'type' => 'text'] + array_intersect_key($noted->data ?? [], ['waiting' => true]));
            Undelivered::check($message->id);
        }
        if ($new) {
            // El aviso del primero salió antes de que existieran estos (0.85.0): el chat y la lista vuelven a pedirse.
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
        }

        return $stopped;
    }

    private function capabilities(?ChannelAccount $account): ?ChannelCapabilities
    {
        return $account !== null ? $this->drivers->capabilitiesOf($account) : null;
    }
}
