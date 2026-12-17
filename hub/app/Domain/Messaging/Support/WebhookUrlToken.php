<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Support\Str;

/**
 * Token en la URL del webhook de un proveedor que no firma lo que manda (0.58.0: Infobip y BulkGate por SMS; lo puede
 * usar cualquier proveedor sin firma). Es la **única** autenticación de esos avisos, así que:
 *
 * - **Por cuenta y rotable** (0.67.0, auditoría C4/D2): la cuenta guarda cifrado en su `config` un token aleatorio
 *   (`webhook_token`, 40 caracteres). «Regenerar la URL» (`rotate`) lo cambia y el anterior deja de valer en el
 *   momento, sin tocar `APP_KEY` ni a las demás cuentas.
 * - **Las cuentas de antes** (sin `webhook_token`) siguen con el token derivado, para no dejar mudas las URL ya pegadas
 *   en los paneles: un HMAC del ID con una clave derivada de `APP_KEY` (y de `app.previous_keys`, para que rotar
 *   `APP_KEY` no las rompa), hasta que alguien la regenere.
 *
 * Se compara con `hash_equals`. La URL con el token solo la ve quien administra el negocio (`ChannelAccountPresenter`).
 */
final class WebhookUrlToken
{
    /** Largo del token en caracteres (160 bits en hexadecimal el derivado; base62 el aleatorio). */
    public const LENGTH = 40;

    /** Dónde va el token aleatorio en el `config` cifrado de la cuenta. */
    public const CONFIG_KEY = 'webhook_token';

    private const CONTEXT = 'igr-webhook-url-token|v1';

    public static function for(ChannelAccount $account): string
    {
        return $account->credential(self::CONFIG_KEY) ?? self::make((string) $account->id, (string) config('app.key'));
    }

    public static function valid(ChannelAccount $account, string $token): bool
    {
        if (strlen($token) !== self::LENGTH) {
            return false;
        }
        $own = $account->credential(self::CONFIG_KEY);
        if ($own !== null) {
            return hash_equals($own, $token);
        }

        return self::validId((string) $account->id, $token);
    }

    /**
     * Si es el token derivado de ese ID (las cuentas de antes). Sirve para responder 410 a la URL vieja de una cuenta ya
     * borrada; con la cuenta a mano se usa `valid()`, que respeta el token propio y la rotación.
     */
    public static function validId(string $accountId, string $token): bool
    {
        if (strlen($token) !== self::LENGTH) {
            return false;
        }
        foreach (self::keys() as $key) {
            if (hash_equals(self::make($accountId, $key), $token)) {
                return true;
            }
        }

        return false;
    }

    /** Un token nuevo para la cuenta: el de antes (aleatorio o derivado) deja de valer. No guarda: lo hace quien llama. */
    public static function rotate(ChannelAccount $account): string
    {
        $token = Str::random(self::LENGTH);
        $account->mergeConfig([self::CONFIG_KEY => $token]);

        return $token;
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
