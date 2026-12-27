<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;

/**
 * A qué conversación le toca un correo (0.96.0, docs/diseno/correo-que-entra.md §3). Un chat por hilo y por persona: dos asuntos distintos son
 * dos chats, y quien se mete en el hilo de otra persona tiene el suyo. Menos quien ya estaba en la conversación (`joined`): a quien se copió
 * se le lee en el mismo chat.
 */
final class MailThread
{
    /** Cuántos correos anteriores del hilo se miran, del más nuevo al más viejo. */
    private const LOOK_BACK = 20;

    /** Sin nada que lo una al hilo, el mismo asunto cuenta hasta aquí. */
    private const SAME_TOPIC_DAYS = 30;

    /** El ID con el que se guarda un correo: el suyo o, si no trae o no cabe, su huella. */
    public static function id(?string $messageId, string $fallback): string
    {
        $id = trim((string) $messageId);

        return $id === '' ? $fallback : (strlen($id) > 190 ? hash('sha256', $id) : $id);
    }

    /** Con qué clave empieza un hilo: el primer correo de la cadena, el mismo para todos los que le responden. */
    public static function key(InboundMail $mail, string $fallback): string
    {
        return hash('sha256', $mail->references[0] ?? $mail->messageId ?? $fallback);
    }

    /**
     * El correo nuestro al que responde, si es uno. Quien lo mandó pudo cambiarle el Message-ID: Amazon pone el suyo y nos lo dice
     * (`provider_message_id`); los demás dejan el nuestro (`msg_…@dominio`, `EmailBuilder`).
     */
    public static function answered(string $workspaceId, InboundMail $mail): ?Message
    {
        foreach (self::recent($mail) as $reference) {
            $message = self::sent($workspaceId, $reference);
            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    /** El correo nuestro con ese Message-ID. */
    private static function sent(string $workspaceId, string $reference): ?Message
    {
        $local = explode('@', $reference, 2)[0];
        $own = preg_match('/^msg_([0-9a-z]{26})$/i', $local, $m) === 1 ? strtoupper($m[1]) : null;

        return Message::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('direction', 'out')->where('channel', Channel::Email->value)
            ->where(fn ($q) => $q->whereIn('provider_message_id', array_values(array_unique([self::id($reference, ''), '<'.$reference.'>', $local])))
                ->when($own !== null, fn ($q) => $q->orWhere('id', $own)))
            ->first();
    }

    /** El chat en el que va, o null si empieza uno. */
    public static function chat(ChannelAccount $account, string $contactId, InboundMail $mail, ?Message $answered): ?Conversation
    {
        $mine = fn () => Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contactId);
        // 1. Trae la cadena de un correo suyo que ya está en un chat.
        $references = array_map(fn (string $r): string => self::id($r, ''), self::recent($mail));
        if ($references !== []) {
            $chat = Message::query()->where('channel_account_id', $account->id)->where('contact_id', $contactId)->where('direction', 'in')
                ->whereIn('provider_message_id', $references)->whereNotNull('conversation_id')->orderByDesc('id')->value('conversation_id');
            $found = is_string($chat) ? $mine()->find($chat) : null;
            if ($found !== null) {
                return $found;
            }
        }
        // 2. Responde a algo que le escribimos en un chat.
        if ($answered?->conversation_id !== null && ($found = $mine()->find($answered->conversation_id)) !== null) {
            return $found;
        }
        // 3. Hay correos que no dicen a qué responden (programas viejos, copiar y pegar): manda el asunto, si es de hace poco.
        $topic = self::topic($mail->topic());
        if ($topic === '') {
            return null;
        }

        return $mine()->where('thread_key', '!=', '')->where('last_message_at', '>=', now()->subDays(self::SAME_TOPIC_DAYS))->orderByDesc('last_message_at')->limit(50)->get()
            ->first(fn (Conversation $c): bool => self::topic(InboundMail::bareSubject((string) $c->subject)) === $topic);
    }

    /**
     * El chat de otra persona en el que ya estaba quien escribe: el cliente lo puso en «Para» o en «Copia», o lo copió el equipo al responder.
     * Su correo se lee ahí, con su nombre, y no abre un contacto nuevo. No es la persona del chat: nada de ella se le cuenta (`InboundEmail::provenFor`).
     */
    public static function joined(ChannelAccount $account, InboundMail $mail, string $writer): ?Conversation
    {
        $references = self::recent($mail);
        if ($references === []) {
            return null;
        }
        $theirs = Message::query()->where('channel_account_id', $account->id)->where('direction', 'in')->whereIn('provider_message_id', array_map(fn (string $r): string => self::id($r, ''), $references));
        $ours = array_filter(array_map(fn (string $r): ?Message => self::sent($account->workspace_id, $r), $references));
        foreach ([...$ours, ...$theirs->orderByDesc('id')->limit(self::LOOK_BACK)->get()->all()] as $message) {
            $payload = (array) $message->payload;
            $there = [...array_column((array) ($payload['cc'] ?? []), 'email'), ...array_values((array) ($payload['mail']['cc'] ?? [])), ...($message->direction === 'in' ? [$payload['mail']['from'] ?? null] : [])];
            $chat = $message->conversation_id !== null && in_array($writer, $there, true) ? Conversation::query()->where('channel_account_id', $account->id)->find($message->conversation_id) : null;
            if ($chat !== null) {
                return $chat;
            }
        }

        return null;
    }

    /** @return list<string> los correos del hilo, del más nuevo al más viejo */
    private static function recent(InboundMail $mail): array
    {
        return array_slice(array_reverse($mail->references), 0, self::LOOK_BACK);
    }

    private static function topic(string $subject): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $subject)));
    }
}
