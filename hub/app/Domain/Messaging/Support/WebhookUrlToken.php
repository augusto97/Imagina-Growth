<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;

/**
 * Token en la URL del webhook de un proveedor que no firma lo que manda (0.58.0: Infobip y BulkGate por SMS; lo puede
 * usar cualquier proveedor sin firma). Es un HMAC del ID de la cuenta con una clave derivada de `APP_KEY`: no se guarda
 * nada y no se puede adivinar el de otra cuenta. Se compara con `hash_equals`. También valen los tokens hechos con las
 * claves anteriores (`app.previous_keys`) para que rotar `APP_KEY` no deje mudos los webhooks ya pegados en los
 * paneles de los proveedores.
 */
final class WebhookUrlToken
{
    /** Largo del token en caracteres hexadecimales (160 bits). */
    public const LENGTH = 40;

    private const CONTEXT = 'igr-webhook-url-token|v1';

    public static function for(ChannelAccount $account): string
    {
        return self::make((string) $account->id, (string) config('app.key'));
    }

    public static function valid(ChannelAccount $account, string $token): bool
    {
        return self::validId((string) $account->id, $token);
    }

    /** Con el ID interno de la cuenta, antes de buscarla: un token malo no dice si la cuenta existe. */
    public static function validId(string $accountId, string $token): bool
    {
        if ($accountId === '' || strlen($token) !== self::LENGTH) {
            return false;
        }
        foreach (self::keys() as $key) {
            if (hash_equals(self::make($accountId, $key), $token)) {
                return true;
            }
        }

        return false;
    }

    /** La URL completa que el cliente pega en el panel del proveedor: `/webhooks/{ruta}/{cuenta}/{token}`. */
    public static function url(ChannelAccount $account, string $route): string
    {
        return ContactLinkToken::base().'/webhooks/'.$route.'/'.$account->publicId().'/'.self::for($account);
    }

    private static function make(string $accountId, string $appKey): string
    {
        $derived = hash_hmac('sha256', self::CONTEXT, $appKey, true);

        return substr(hash_hmac('sha256', 'account|'.$accountId, $derived), 0, self::LENGTH);
    }

    /** @return list<string> */
    private static function keys(): array
    {
        $previous = array_values(array_filter((array) config('app.previous_keys', []), fn ($k) => is_string($k) && $k !== ''));

        return array_merge([(string) config('app.key')], $previous);
    }
}
