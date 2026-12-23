<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Realtime;

use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;

/**
 * Los cambios de estado de lo que se escribe en el chat se ven en vivo (0.10.3): al salir, al entregarse, al leerse, al
 * fallar o al quedar aplazado, la bandeja recibe `inbox.updated` con el motivo `delivery` y vuelve a pedir solo ese chat.
 * Antes el reloj del mensaje seguía ahí hasta la siguiente consulta (30 s con tiempo real). Solo los mensajes de la
 * bandeja y del agente con IA (`source_type = inbox`): las campañas y los flujos no llenan el canal de avisos. Si el mensaje no
 * salió (0.84.0), aquí el chat vuelve a esperar y se avisa (`Undelivered`).
 */
final class ChatPulse
{
    /** Lo que se escribe en el chat: la bandeja y el agente con IA. */
    public const LIVE_SOURCES = ['inbox'];

    public static function delivery(Message $message): void
    {
        if ($message->direction !== 'out' || ! in_array($message->source_type, self::LIVE_SOURCES, true)) {
            return;
        }
        if (in_array($message->status, Undelivered::STATUSES, true)) {
            app(Undelivered::class)->handle($message);
        }
        // Quien envía desde el chat liga el mensaje a la conversación justo después de despacharlo; si el envío salió
        // antes, la conversación es su `source_id`.
        $id = $message->conversation_id ?? $message->source_id;
        $conversation = $id !== null ? Conversation::query()->find($id) : null;
        if ($conversation !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'delivery', $conversation->assignee_id));
        }
    }
}
