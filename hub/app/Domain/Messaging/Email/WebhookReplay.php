<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Una entrega firmada se acepta una sola vez (0.58.0): el token de Mailgun, el `svix-id` de Resend o la hora y el cuerpo
 * firmados de SendGrid quedan en la caché de la cuenta (`ws:{id}:igr:mail-hook:…`) durante la tolerancia de la firma; uno repetido
 * en ese tiempo es una repetición y se rechaza.
 */
final class WebhookReplay
{
    public static function firstTime(ChannelAccount $account, string $delivery, int $ttlSeconds): bool
    {
        $key = RedisKey::for($account->workspace_id, 'igr:mail-hook:'.$account->id.':'.hash('sha256', $delivery));

        return Cache::add($key, 1, now()->addSeconds(max(60, $ttlSeconds)));
    }
}
