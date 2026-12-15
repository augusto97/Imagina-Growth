<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Cuándo llegó el último aviso válido del proveedor a la URL de la cuenta (0.58.0). Con los webhooks que el cliente
 * pega a mano en el panel del proveedor (Infobip, BulkGate) es la única forma de saber que quedó bien: la tarjeta dice
 * «Falta configurar el aviso» hasta que llega el primero. Solo la hora, en la caché del espacio de trabajo.
 */
final class WebhookSeen
{
    /** Días que se recuerda el último aviso. */
    public const DAYS = 30;

    /** Segundos entre escrituras: una ráfaga de reportes escribe una vez. */
    private const THROTTLE_SECONDS = 60;

    public static function mark(ChannelAccount $account): void
    {
        $key = self::key($account);
        if (Cache::add($key.':lock', 1, self::THROTTLE_SECONDS)) {
            Cache::put($key, now()->toIso8601String(), now()->addDays(self::DAYS));
        }
    }

    public static function last(ChannelAccount $account): ?string
    {
        $value = Cache::get(self::key($account));

        return is_string($value) ? $value : null;
    }

    private static function key(ChannelAccount $account): string
    {
        return RedisKey::for((string) $account->workspace_id, 'webhook_seen:'.$account->id);
    }
}
