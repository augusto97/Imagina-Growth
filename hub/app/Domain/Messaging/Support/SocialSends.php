<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Lo que Imagina Growth envía por Messenger e Instagram (0.77.0). Meta avisa también de esos envíos (`is_echo`), y sin esto
 * parecerían escritos por el equipo desde la app: se duplicarían y apagarían a la IA. El `app_id` del aviso no basta:
 * Meta no lo documenta en Instagram, y una cuenta conectada a mano envía con la app del negocio.
 *
 * - Mientras un envío espera la respuesta de Meta queda anotado a quién va: un aviso de esa persona que llega antes que el
 *   ID se mira otra vez cuando el envío ya terminó (`RecordBusinessAppEcho`, `WAIT` segundos después).
 * - El ID que devuelve Meta se guarda un día, también el de lo que no queda como mensaje propio (el pie de un archivo).
 */
final class SocialSends
{
    /** Más que lo que un envío espera a Meta (20 s, `MetaSocialDriver::post`). */
    public const WAIT = 25;

    /**
     * @param  string|null  $to  a quién va (PSID o IGSID), o null si todavía no se sabe (la respuesta a un comentario)
     * @param  callable(): SendResult  $send
     */
    public static function track(ChannelAccount $account, ?string $to, callable $send): SendResult
    {
        $key = self::sendingKey($account, $to);
        Cache::put($key, 1, now()->addSeconds(self::WAIT));
        try {
            $result = $send();
            if ($result->providerMessageId !== null) {
                Cache::put(self::sentKey($account, $result->providerMessageId), 1, now()->addDay());
            }

            return $result;
        } finally {
            Cache::forget($key); // después de guardar el ID: quien ya no lo ve en curso lo encuentra enviado
        }
    }

    /** ¿Hay un envío a esa persona (o una respuesta a un comentario) esperando a Meta? */
    public static function sending(ChannelAccount $account, string $to): bool
    {
        return Cache::has(self::sendingKey($account, $to)) || Cache::has(self::sendingKey($account, null));
    }

    public static function sent(ChannelAccount $account, string $providerMessageId): bool
    {
        return Cache::has(self::sentKey($account, $providerMessageId));
    }

    private static function sendingKey(ChannelAccount $account, ?string $to): string
    {
        return RedisKey::for($account->workspace_id, 'social_sending:'.$account->id.':'.($to !== null ? sha1($to) : 'comment'));
    }

    private static function sentKey(ChannelAccount $account, string $providerMessageId): string
    {
        return RedisKey::for($account->workspace_id, 'social_sent:'.$account->id.':'.sha1($providerMessageId));
    }
}
