<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\RedisKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Una entrega firmada se acepta una sola vez (0.58.0): el token de Mailgun, el `svix-id` de Resend o la hora y el cuerpo
 * firmados de SendGrid quedan en la caché de la cuenta (`ws:{id}:igr:mail-hook:…`) durante la tolerancia de la firma; uno repetido
 * en ese tiempo es una repetición y se rechaza.
 *
 * La entrega se toma al verificar (con `Cache::add`, así dos copias a la vez no se procesan las dos) y queda anotada en
 * la petición (`ATTRIBUTE`). Si el aviso no se procesa (429 por el tope de la cuenta o un error al aplicarlo),
 * `EmailWebhookController` la suelta con `release()`: el reintento del proveedor con el mismo cuerpo pasa.
 */
final class WebhookReplay
{
    /** Atributo de la petición con la llave de la entrega que tomó. */
    public const ATTRIBUTE = 'igr_mail_hook_replay';

    public static function firstTime(ChannelAccount $account, string $delivery, int $ttlSeconds, ?Request $request = null): bool
    {
        $key = RedisKey::for($account->workspace_id, 'igr:mail-hook:'.$account->id.':'.hash('sha256', $delivery));
        $first = Cache::add($key, 1, now()->addSeconds(max(60, $ttlSeconds)));
        if ($first && $request !== null) {
            $request->attributes->set(self::ATTRIBUTE, $key);
        }

        return $first;
    }

    /** Suelta la entrega que tomó esta petición (el aviso no se procesó), para que el reintento del proveedor pase. */
    public static function release(Request $request): void
    {
        $key = $request->attributes->get(self::ATTRIBUTE);
        if (is_string($key) && $key !== '') {
            Cache::forget($key);
            $request->attributes->remove(self::ATTRIBUTE);
        }
    }
}
