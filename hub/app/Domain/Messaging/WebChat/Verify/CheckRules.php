<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Los topes de la comprobación (0.90.0, `igr-public.chat_check`). Se miran y se cuentan antes de buscar a nadie: son los mismos si
 * ese correo es de un cliente o de nadie.
 */
final class CheckRules
{
    public static function get(string $key, int $default): int
    {
        return max(1, (int) config('igr-public.chat_check.'.$key, $default));
    }

    /** ¿Se puede mandar otro código? Los segundos que faltan, o null (y lo cuenta). */
    public static function send(Workspace $workspace, Conversation $conversation, string $bidx, ?string $network): ?int
    {
        $key = fn (string $what): string => RedisKey::for($workspace->id, 'chat-check:'.$what);

        return PublicLimit::attempt([
            [$key('again:'.$conversation->id), 1, self::get('resend_seconds', 30)],
            [$key('chat:'.$conversation->id), self::get('per_chat_per_hour', 3), 3600],
            [$key('to:h:'.$bidx), self::get('per_address_per_hour', 3), 3600],
            [$key('to:d:'.$bidx), self::get('per_address_per_day', 5), 86400],
            [$key('all'), self::get('per_workspace_per_hour', 200), 3600],
            ...($network !== null ? [[$key('net:'.$network), self::get('per_network_per_hour', 20), 3600]] : []),
        ]);
    }

    /** ¿Ya pidió todos los que se pueden desde este chat? Entonces lo ayuda una persona. */
    public static function chatSpent(Workspace $workspace, Conversation $conversation): bool
    {
        return PublicLimit::blocked(RedisKey::for($workspace->id, 'chat-check:chat:'.$conversation->id), self::get('per_chat_per_hour', 3)) !== null;
    }

    /** Cuánto falta para poder pedir otro desde este chat (0: ya se puede). */
    public static function resendIn(Workspace $workspace, Conversation $conversation): int
    {
        return PublicLimit::blocked(RedisKey::for($workspace->id, 'chat-check:again:'.$conversation->id), 1) ?? 0;
    }

    /**
     * Desde qué red escribió (su huella, `ClientIp::key`): si la persona ya puso su correo en la pregunta, el agente pide el código por ella
     * y ese envío también cuenta para su red. Sin saberla no lo pide: la persona lo escribe en la tarjeta.
     */
    public static function rememberNetwork(ChannelAccount $account, Contact $contact, ?string $network): void
    {
        if ($network !== null) {
            Cache::put(RedisKey::for((string) $account->workspace_id, 'chat-check:from:'.$account->id.':'.$contact->id), $network, 3600);
        }
    }

    public static function network(Conversation $chat): ?string
    {
        $network = Cache::get(RedisKey::for((string) $chat->workspace_id, 'chat-check:from:'.$chat->channel_account_id.':'.$chat->contact_id));

        return is_string($network) ? $network : null;
    }

    /** Códigos probados desde una misma red, en cualquier chat del negocio: los segundos que faltan, o null (y lo cuenta). */
    public static function tries(Workspace $workspace, ?string $network): ?int
    {
        return $network === null ? null : PublicLimit::attempt([
            [RedisKey::for($workspace->id, 'chat-check:try:'.$network), self::get('tries_per_network_per_hour', 60), 3600],
        ]);
    }
}
