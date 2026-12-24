<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Builder;

/**
 * ¿Alguien del equipo se encargó del chat mientras la IA preparaba su respuesta, o mientras la respuesta esperaba en la fila
 * (0.84.0, auditoría C1)? Escribió, lo tomó, apagó la IA, lo cerró o bloqueó a la persona: lo que la IA tenía para decir ya no va.
 *
 * Una respuesta puede tardar 20 segundos en escribirse. Sin esto al cliente le llegaban las dos, o un «Te comunico con una persona
 * de nuestro equipo» después de que esa persona ya le había respondido.
 */
final class TeamStepsIn
{
    /** El motivo del turno (`handoff_reason`, con el estado `superseded`). No cuenta como atendido: si se lo devuelven, responde. */
    public const REASON = 'team_first';

    /** La clave de lo que escribe el agente en el chat: `agent:{turno}` y sus partes (`:handoff`, `:photo:1`…). */
    private const AGENT_KEY = 'agent:';

    /**
     * Antes de enviar o de pasar el chat (`SalesAgent`), releyendo cómo está ahora. También cuenta lo que una persona acaba de mandar y
     * todavía puede deshacer (0.88.0, `HeldSends`): si lo deshace, la IA vuelve a intentarlo.
     *
     * @param  string  $seenUntil  el último mensaje que leyó el turno
     * @param  bool  $followUp  un seguimiento: puede salir con la IA en pausa, así que solo cuenta lo que cambió desde que empezó
     */
    public static function during(Conversation $before, string $seenUntil, bool $followUp = false): bool
    {
        $now = Conversation::query()->find($before->id);
        if ($now === null || $now->isBlocked()) {
            return true;
        }
        $still = $followUp ? $now->status === $before->status && $now->ai_mode === $before->ai_mode : $now->status !== 'closed' && $now->ai_mode === 'auto';

        return ! $still || self::wrote($now->id, $seenUntil) || HeldSends::pending($now->id);
    }

    /** ¿Lo escribió la IA? */
    public static function fromAgent(Message $message): bool
    {
        return str_starts_with((string) $message->idempotency_key, self::AGENT_KEY);
    }

    /** Justo antes de salir de la fila (`SendMessageJob`): solo para lo que escribió el agente, y solo lo que hizo una persona. */
    public static function whileQueued(Message $message): bool
    {
        $chat = $message->conversation_id ?? $message->source_id;
        if ($message->source_type !== 'inbox' || $chat === null || ! self::fromAgent($message)
            // «Volver a enviar» (`RetryInboxMessage`): lo pidió una persona.
            || isset(((array) $message->payload)['retried_by'])) {
            return false;
        }
        if (self::wrote($chat, $message->id)) {
            return true;
        }
        $now = Conversation::query()->find($chat);
        [$off, $closed] = [$now?->ai_mode === 'off', $now?->status === 'closed'];
        if (! $off && ! $closed) {
            return false;
        }

        // Que esté apagada o cerrado no basta: también la apaga y lo cierra la propia IA, y un seguimiento sale con ella en pausa.
        return ConversationEvent::query()->where('conversation_id', $chat)->whereIn('kind', ['ai_mode', 'status'])
            ->where('created_at', '>=', $message->created_at)->get(['actor', 'kind', 'data'])
            ->contains(fn (ConversationEvent $e): bool => PrefixedId::isUlid($e->actor)
                && (($off && ($e->data['mode'] ?? null) === 'off') || ($closed && ($e->data['to'] ?? null) === 'closed')));
    }

    /**
     * Una persona escribió después de ese mensaje, desde la bandeja o el celular. Por el ULID, que ordena en el tiempo con
     * milisegundos (la hora del registro solo tiene segundos).
     */
    public static function wrote(string $conversationId, string $afterMessageId): bool
    {
        return self::byPeople(Message::query()->where('conversation_id', $conversationId)->where('direction', 'out')->where('id', '>', $afterMessageId))->exists();
    }

    /**
     * De los salientes de un chat, los que escribió una persona del equipo.
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    public static function byPeople(Builder $query): Builder
    {
        return $query->whereIn('source_type', ['inbox', ...BusinessAppMessages::SOURCES])
            ->where(fn ($q) => $q->whereNull('idempotency_key')->orWhere(fn ($q) => $q->where('idempotency_key', 'not like', self::AGENT_KEY.'%')
                ->where('idempotency_key', 'not like', AutoReply::KEY_PREFIX.'%')));
    }
}
