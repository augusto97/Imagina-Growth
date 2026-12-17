<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Models\Flow;
use Illuminate\Support\Str;

/**
 * Secretos de un flujo: la firma de los webhooks salientes (derivada, no se guarda) y el token del webhook de entrada.
 *
 * El token de entrada (0.67.0, auditoría C15) es `{id público}.{secreto}`: el secreto es el aleatorio que el flujo guarda
 * cifrado después de «Regenerar la URL» (`inbound_secret`) o, mientras no lo tenga, el derivado de antes (un HMAC de
 * `APP_KEY`, también con `app.previous_keys`, para no romper las URL ya pegadas). Con el aleatorio, el derivado ya no vale.
 */
final class FlowSecrets
{
    public const SECRET_LENGTH = 32;

    public static function webhookSecret(Flow $flow): string
    {
        return 'whsec_'.substr(hash_hmac('sha256', 'flow-webhook-out:'.$flow->id, (string) config('app.key')), 0, 40);
    }

    /** Token del endpoint público `/webhooks/flows/{token}` (disparador de webhook). */
    public static function inboundToken(Flow $flow): string
    {
        $own = $flow->inbound_secret;

        return $flow->publicId().'.'.(is_string($own) && $own !== '' ? $own : self::derived($flow, (string) config('app.key')));
    }

    /** Un token nuevo para el flujo; el de antes deja de valer. No guarda: lo hace quien llama. */
    public static function rotate(Flow $flow): string
    {
        $flow->forceFill(['inbound_secret' => Str::random(self::SECRET_LENGTH)]);

        return self::inboundToken($flow);
    }

    /** El flujo del token, o null si el token no es el vigente de un flujo. */
    public static function flowFor(string $token): ?Flow
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || strlen($parts[1]) !== self::SECRET_LENGTH) {
            return null;
        }
        $flow = Flow::withoutWorkspaceScope()->find(substr($parts[0], strlen(Flow::ID_PREFIX) + 1));
        if (! $flow instanceof Flow || $flow->publicId() !== $parts[0]) {
            return null;
        }
        $own = $flow->inbound_secret;
        if (is_string($own) && $own !== '') {
            return hash_equals($own, $parts[1]) ? $flow : null;
        }
        foreach (self::keys() as $key) {
            if (hash_equals(self::derived($flow, $key), $parts[1])) {
                return $flow;
            }
        }

        return null;
    }

    public static function verifyInbound(string $token): ?string
    {
        return self::flowFor($token)?->id;
    }

    private static function derived(Flow $flow, string $appKey): string
    {
        return substr(hash_hmac('sha256', 'flow-webhook-in:'.$flow->id, $appKey), 0, self::SECRET_LENGTH);
    }

    /** @return list<string> */
    private static function keys(): array
    {
        $previous = array_values(array_filter((array) config('app.previous_keys', []), fn ($k) => is_string($k) && $k !== ''));

        return array_merge([(string) config('app.key')], $previous);
    }
}
