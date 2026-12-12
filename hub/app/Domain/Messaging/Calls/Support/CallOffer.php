<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * La oferta SDP de una llamada mientras suena (0.35.0, docs/diseno/llamadas-whatsapp.md §4): **nunca en MariaDB**. Va
 * cifrada con la clave de la app en la caché del espacio de trabajo (`ws:{id}:call:offer:{llamada}`) a lo sumo
 * `igr-messaging.meta.calls.offer_ttl_seconds` (120 s): lo que Meta deja sonar. Se borra al contestar, rechazar o
 * terminar. La pide solo quien puede contestar (`GET inbox/calls/{id}`).
 *
 * En una llamada que hace el negocio (0.36.0) es al revés: la oferta sale del navegador y la **respuesta** SDP de Meta
 * llega por el webhook; va igual de cifrada (`ws:{id}:call:answer:{llamada}`) y la pide solo quien llamó.
 */
final class CallOffer
{
    public const MAX_TTL = 120;

    public static function put(string $workspaceId, string $callId, string $sdp): void
    {
        Cache::put(self::key($workspaceId, $callId), Crypt::encryptString($sdp), self::ttl());
    }

    public static function get(string $workspaceId, string $callId): ?string
    {
        $value = Cache::get(self::key($workspaceId, $callId));
        if (! is_string($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function forget(string $workspaceId, string $callId): void
    {
        Cache::forget(self::key($workspaceId, $callId));
    }

    public static function putAnswer(string $workspaceId, string $callId, string $sdp): void
    {
        Cache::put(self::key($workspaceId, $callId, 'answer'), Crypt::encryptString($sdp), self::ttl());
    }

    public static function answer(string $workspaceId, string $callId): ?string
    {
        $value = Cache::get(self::key($workspaceId, $callId, 'answer'));
        if (! is_string($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function forgetAnswer(string $workspaceId, string $callId): void
    {
        Cache::forget(self::key($workspaceId, $callId, 'answer'));
    }

    public static function ttl(): int
    {
        return max(10, min(self::MAX_TTL, (int) config('igr-messaging.meta.calls.offer_ttl_seconds', self::MAX_TTL)));
    }

    private static function key(string $workspaceId, string $callId, string $kind = 'offer'): string
    {
        return RedisKey::for($workspaceId, 'call:'.$kind.':'.$callId);
    }
}
