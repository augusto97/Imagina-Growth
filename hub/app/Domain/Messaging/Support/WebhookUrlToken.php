<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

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
 * - **El token de antes, 48 horas** (0.69.9, solo Infobip): Infobip recibe la URL de los reportes en cada envío y
 *   reintenta un reporte hasta unas 41 horas, así que al regenerarla los SMS ya enviados seguirían reportando a la URL
 *   vieja. El token anterior (`webhook_token_previous`, con la hora en `webhook_token_rotated_at`) sirve
 *   `PREVIOUS_HOURS` horas **solo para reportes de entrega**: `SmsWebhookController` descarta lo demás.
 *
 * Se compara con `hash_equals`. La URL con el token solo la ve quien administra el negocio (`ChannelAccountPresenter`).
 */
final class WebhookUrlToken
{
    /** Largo del token en caracteres (160 bits en hexadecimal el derivado; base62 el aleatorio). */
    public const LENGTH = 40;

    /** Dónde va el token aleatorio en el `config` cifrado de la cuenta. */
    public const CONFIG_KEY = 'webhook_token';

    /** El token de antes de regenerar la URL y cuándo se regeneró (en el `config` cifrado de la cuenta). */
    public const PREVIOUS_KEY = 'webhook_token_previous';

    public const ROTATED_AT_KEY = 'webhook_token_rotated_at';

    /** Horas que el token de antes sigue sirviendo para los reportes de entrega de Infobip. */
    public const PREVIOUS_HOURS = 48;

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

    /**
     * Un token nuevo para la cuenta: el de antes (aleatorio o derivado) deja de valer, salvo para los reportes de entrega
     * de Infobip durante `PREVIOUS_HOURS` (`validPrevious`). No guarda: lo hace quien llama.
     */
    public static function rotate(ChannelAccount $account): string
    {
        $previous = self::for($account);
        $token = Str::random(self::LENGTH);
        $account->mergeConfig([self::CONFIG_KEY => $token, self::PREVIOUS_KEY => $previous, self::ROTATED_AT_KEY => now()->toIso8601String()]);

        return $token;
    }

    /** Si es el token de antes de regenerar la URL y todavía no pasan `PREVIOUS_HOURS` horas. */
    public static function validPrevious(ChannelAccount $account, string $token): bool
    {
        $previous = $account->credential(self::PREVIOUS_KEY);
        $rotatedAt = $account->credential(self::ROTATED_AT_KEY);
        if ($previous === null || $rotatedAt === null || strlen($token) !== self::LENGTH) {
            return false;
        }
        try {
            $until = CarbonImmutable::parse($rotatedAt)->addHours(self::PREVIOUS_HOURS);
        } catch (Throwable) {
            return false;
        }

        return $until->isFuture() && hash_equals($previous, $token);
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
