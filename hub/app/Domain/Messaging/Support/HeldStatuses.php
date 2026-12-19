<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Channels\Data\StatusUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Estados que llegan antes que el ID del mensaje (0.69.9). Meta avisa que los webhooks pueden llegar desordenados, y un
 * «enviado» o un «falló» rápido puede llegar antes de que el envío guarde `provider_message_id`: antes se perdía. Ahora
 * se guarda `MINUTES` minutos (hasta `MAX` por mensaje) y se aplica cuando el envío guarda el ID (`SendMessageJob`) o,
 * si el envío ya lo guardó mientras tanto, enseguida (`WebhookProcessor`). Solo los avances de un envío (`STATUSES`),
 * guardados como arreglos (la caché no deserializa objetos) y sin datos personales: el ID del proveedor, el estado, la
 * hora, el error, su código y el tipo de precio.
 */
final class HeldStatuses
{
    public const MINUTES = 10;

    public const MAX = 10;

    public const STATUSES = ['sent', 'delivered', 'read', 'failed'];

    /**
     * @param  list<string>  $providers
     * @param  list<string>|null  $accountIds
     */
    public static function hold(array $providers, StatusUpdate $update, ?array $accountIds): void
    {
        if ($update->providerMessageId === '' || strlen($update->providerMessageId) > 255 || ! in_array($update->status, self::STATUSES, true)) {
            return;
        }
        $key = self::key($update->providerMessageId);
        $held = Cache::get($key);
        $held = is_array($held) ? $held : [];
        if (count($held) >= self::MAX) {
            return;
        }
        $held[] = ['providers' => $providers, 'accounts' => $accountIds, 'update' => [
            'id' => $update->providerMessageId, 'status' => $update->status, 'at' => $update->at->getTimestamp(),
            'error' => $update->error !== null ? mb_substr($update->error, 0, 500) : null, 'code' => $update->errorCode, 'pricing' => $update->pricing,
        ]];
        Cache::put($key, $held, now()->addMinutes(self::MINUTES));
    }

    /**
     * Los estados guardados de ese ID (y los borra).
     *
     * @return list<array{providers: list<string>, accounts: list<string>|null, update: StatusUpdate}>
     */
    public static function pull(string $providerMessageId): array
    {
        if ($providerMessageId === '') {
            return [];
        }
        $held = Cache::pull(self::key($providerMessageId));
        if (! is_array($held)) {
            return [];
        }

        $out = [];
        foreach ($held as $item) {
            $u = is_array($item) && is_array($item['update'] ?? null) ? $item['update'] : null;
            if ($u === null || ! is_array($item['providers'] ?? null) || ! is_string($u['status'] ?? null) || ! is_int($u['at'] ?? null)) {
                continue;
            }
            $str = fn (string $k): ?string => is_string($u[$k] ?? null) ? $u[$k] : null;
            $out[] = [
                'providers' => array_values(array_map(strval(...), $item['providers'])),
                'accounts' => is_array($item['accounts'] ?? null) ? array_values(array_map(strval(...), $item['accounts'])) : null,
                'update' => new StatusUpdate($providerMessageId, $u['status'], CarbonImmutable::createFromTimestamp($u['at']), $str('error'), $str('code'), pricing: $str('pricing')),
            ];
        }

        return $out;
    }

    private static function key(string $providerMessageId): string
    {
        return 'igr:heldstatus:'.hash('sha256', $providerMessageId);
    }
}
