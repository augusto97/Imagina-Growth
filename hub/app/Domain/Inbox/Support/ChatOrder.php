<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Los mensajes de un chat salen en el orden en que se escribieron (0.84.0). Lo que vuelve a la fila (el número manda uno por
 * segundo, WhatsApp falló un momento) regresa en cualquier orden, y con varios procesos el segundo puede ganarle al primero:
 * «Son 90 mil» llegaba antes que «Claro, sí hay». `SendMessageJob` pregunta antes de enviar.
 *
 * Solo se esperan entre sí los del mismo chat que van por él (la bandeja y la IA). Uno aplazado o que no salió no detiene a los
 * demás, y a uno que no sale en `WAIT_SECONDS` ya no se le espera.
 */
final class ChatOrder
{
    public const WAIT_SECONDS = 90;

    /**
     * Las esperas entre intentos de lo que va por un chat (`SendMessageJob::BACKOFF` es la de lo demás): al otro lado hay
     * alguien esperando. La última da tiempo a una caída corta de WhatsApp.
     *
     * @var list<int>
     */
    public const BACKOFF = [5, 15, 45, 600];

    /** Lo que se mira hacia atrás: un mensaje no vive más de un día en la fila (`SendMessageJob::retryUntil`). */
    private const LOOK_BACK_HOURS = 24;

    /** Un segundo como mucho con el proceso tomado, y solo si otro ya está enviando el anterior. */
    private const PEEKS = 10;

    /** ¿Hay uno de antes de este chat que todavía no sale? Entonces vuelve a la fila. */
    public static function waits(Message $message): bool
    {
        // Recién creado puede que el chat todavía no lo haya anotado: su origen dice cuál es.
        $chat = in_array($message->source_type, ChatPulse::LIVE_SOURCES, true) ? $message->conversation_id ?? $message->source_id : null;
        if ($chat === null) {
            return false;
        }
        for ($peek = 1; ($before = self::before($message, $chat)) !== null; $peek++) {
            // En la fila puede que otro proceso lo esté tomando en este instante; si no, no hay nada que esperar aquí.
            if ($peek > ($before->status === 'sending' ? self::PEEKS : 1)) {
                return ! self::waitedEnough($message);
            }
            Sleep::for(100)->milliseconds();
        }

        return false;
    }

    /** El más viejo de los que van antes que este y siguen sin salir. */
    private static function before(Message $message, string $chat): ?Message
    {
        $order = fn (Message $m): array => [($m->queued_at ?? $m->created_at)?->getTimestamp() ?? 0, (string) $m->id];

        return Message::query()->where('conversation_id', $chat)->where('created_at', '>=', now()->subHours(self::LOOK_BACK_HOURS))
            ->where('direction', 'out')->whereIn('source_type', ChatPulse::LIVE_SOURCES)->whereIn('status', ['queued', 'sending'])->where('id', '!=', $message->id)
            ->get(['id', 'workspace_id', 'status', 'queued_at', 'created_at'])
            ->filter(fn (Message $m): bool => ($order($m) <=> $order($message)) < 0)->sortBy($order)->first();
    }

    private static function waitedEnough(Message $message): bool
    {
        $key = RedisKey::for($message->workspace_id, 'messages:behind:'.$message->id);
        Cache::add($key, now()->getTimestamp(), 3600);

        return now()->getTimestamp() - (int) Cache::get($key) > self::WAIT_SECONDS;
    }
}
