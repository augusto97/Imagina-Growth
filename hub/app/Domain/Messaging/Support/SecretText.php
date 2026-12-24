<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Support\Tenancy\RedisKey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Lo que un mensaje lleva pero nadie debe volver a leer (0.90.0): el código que comprueba quién es la persona del chat de la
 * web. En `messages`, en la bandeja y en el perfil queda tapado (`MASK`); el de verdad espera cifrado en la caché unos minutos y
 * `SendMessageJob` lo pone en el momento de salir. Si ya venció, el mensaje no sale: llegaría un código que no sirve.
 */
final class SecretText
{
    public const MASK = '••••••';

    public static function seal(string $workspaceId, string $messageId, string $secret, int $seconds): void
    {
        Cache::put(self::key($workspaceId, $messageId), Crypt::encryptString($secret), max(1, $seconds));
    }

    /** El de verdad, o null si ya venció o ya salió. */
    public static function open(string $workspaceId, string $messageId): ?string
    {
        $sealed = Cache::get(self::key($workspaceId, $messageId));
        if (! is_string($sealed)) {
            return null;
        }
        try {
            return Crypt::decryptString($sealed);
        } catch (DecryptException) {
            return null; // se cambió la clave de la app: es como si hubiera vencido
        }
    }

    public static function forget(string $workspaceId, string $messageId): void
    {
        Cache::forget(self::key($workspaceId, $messageId));
    }

    /**
     * El contenido con el secreto en su lugar, en cualquier nivel.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function reveal(array $value, string $secret): array
    {
        return array_map(fn (mixed $v): mixed => match (true) {
            is_array($v) => self::reveal($v, $secret),
            is_string($v) => str_replace(self::MASK, $secret, $v),
            default => $v,
        }, $value);
    }

    private static function key(string $workspaceId, string $messageId): string
    {
        return RedisKey::for($workspaceId, 'secret-text:'.$messageId);
    }
}
