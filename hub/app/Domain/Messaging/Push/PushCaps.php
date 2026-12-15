<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;

/**
 * Los topes propios de los avisos del navegador (0.57.0, `SendPolicy` paso 0b): por **suscripción**, no por contacto,
 * `ShopperPush::PUSH_PER_DAY` al día y `PUSH_PER_WEEK` a la semana (Chrome quita el permiso a los sitios que avisan
 * demasiado). Viven en Redis (`ws:{id}:pushcap:{sps}:d:{Ymd}` y `:w:{oW}`, con el día y la semana locales) y se
 * revisan y reservan en una sola operación. No tocan el cupo de marketing de WhatsApp, correo o SMS del contacto.
 */
final class PushCaps
{
    private const SCRIPT = <<<'LUA'
        local d = tonumber(redis.call('GET', KEYS[1]) or '0')
        if d >= tonumber(ARGV[1]) then return 'day' end
        local w = tonumber(redis.call('GET', KEYS[2]) or '0')
        if w >= tonumber(ARGV[2]) then return 'week' end
        if ARGV[3] == '1' then
          redis.call('INCR', KEYS[1]) redis.call('EXPIRE', KEYS[1], 172800)
          redis.call('INCR', KEYS[2]) redis.call('EXPIRE', KEYS[2], 1036800)
        end
        return 'ok'
        LUA;

    /** `ok`, `day` o `week`; con `reserve` aparta el cupo si hay. `$local` es la hora en la zona del destinatario. */
    public static function check(string $workspaceId, string $subscriptionId, CarbonImmutable $local, bool $reserve): string
    {
        $keys = self::keys($workspaceId, $subscriptionId, $local);

        return (string) Redis::connection()->eval(self::SCRIPT, 2, $keys['day'], $keys['week'], ShopperPush::PUSH_PER_DAY, ShopperPush::PUSH_PER_WEEK, $reserve ? '1' : '0');
    }

    /** Devuelve el cupo si el aviso no llegó al servicio de push. */
    public static function release(string $workspaceId, string $subscriptionId, CarbonImmutable $local): void
    {
        $redis = Redis::connection();
        foreach (self::keys($workspaceId, $subscriptionId, $local) as $key) {
            if ((int) $redis->get($key) > 0) {
                $redis->decr($key);
            }
        }
    }

    /** @return array{day: string, week: string} */
    private static function keys(string $workspaceId, string $subscriptionId, CarbonImmutable $local): array
    {
        $base = 'ws:'.$workspaceId.':pushcap:'.$subscriptionId;

        return ['day' => $base.':d:'.$local->format('Ymd'), 'week' => $base.':w:'.$local->format('oW')];
    }
}
