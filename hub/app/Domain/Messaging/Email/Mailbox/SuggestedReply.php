<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * El borrador que dejó la IA en un correo sale una sola vez (0.96.0): si dos personas lo tienen abierto y las dos lo envían, a la persona no le
 * llegan dos correos iguales. `draft_id` es el `agt_…` de `ai_suggestion`; en un chat no se usa.
 */
final class SuggestedReply
{
    /** Mientras el primero termina de salir. */
    private const SENDING_SECONDS = 15;

    /**
     * Lo aparta para ese envío. El mismo envío repetido (`client_id`) pasa siempre: no llega dos veces.
     *
     * @throws InvalidArgumentException si alguien ya contestó ese correo
     */
    public static function claim(Conversation $chat, mixed $draft, string $clientId): void
    {
        $turnId = $chat->isMail() && is_string($draft) ? PrefixedId::decode(AgentTurn::ID_PREFIX, $draft) : null;
        $turn = $turnId !== null ? AgentTurn::query()->where('conversation_id', $chat->id)->find($turnId) : null;
        $mail = $turn !== null ? Message::query()->where('conversation_id', $chat->id)->find($turn->inbound_message_id) : null;
        if ($turn === null || $mail === null) {
            return;
        }
        $key = RedisKey::for($chat->workspace_id, 'mail:draft:'.$turn->id);
        if (Cache::get($key) === $clientId) {
            return;
        }
        if (HeldSends::pending($chat->id) || RunConversationAgent::answered($chat, $mail) || ! Cache::add($key.':sending', $clientId, self::SENDING_SECONDS)) {
            throw new InvalidArgumentException(__('Alguien de tu equipo ya contestó este correo. Míralo antes de enviar otro.'));
        }
        Cache::put($key, $clientId, now()->addDay());
    }

    /** Ya se supo qué pasó con ese envío. Desde aquí manda lo que haya en el chat: si no salió, o lo deshacen, otra persona lo puede enviar. */
    public static function settled(Conversation $chat, mixed $draft): void
    {
        $turnId = is_string($draft) ? PrefixedId::decode(AgentTurn::ID_PREFIX, $draft) : null;
        if ($turnId !== null) {
            Cache::forget(RedisKey::for($chat->workspace_id, 'mail:draft:'.$turnId).':sending');
        }
    }
}
