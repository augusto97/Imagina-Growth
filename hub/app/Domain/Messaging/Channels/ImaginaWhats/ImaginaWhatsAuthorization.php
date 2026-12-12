<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use App\Domain\Connections\Support\OAuthStates;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Conectar Imagina Whats sin copiar la clave (0.34.0, revisión de módulos A14; modulos.md M07): el hub es un cliente
 * público de OAuth 2.1 con PKCE (RFC 6749, RFC 7636) en Imagina Whats.
 *
 * 1. `start`: la URL de autorización de Imagina Whats con `client_id`, `redirect_uri` (la vuelta del hub), los
 *    permisos de `igr-messaging.imagina_whats.abilities` (y los opcionales, 0.36.4) en `scope`, el `state` de `OAuthStates` (clave
 *    `imagina_whats`, amarrado a la persona y al espacio de trabajo) y el desafío S256.
 * 2. `complete`: con el `state` de vuelta y el `code`, canjea el código en el `token_path` de Imagina Whats y recibe la
 *    clave de API (`access_token`). La clave nunca viaja al navegador ni a la URL: queda cifrada en la caché durante
 *    `grant_minutes`, amarrada a la persona y al espacio de trabajo (una por persona), y la SPA sigue con
 *    `authorized: true` (elegir el número y aceptar el riesgo, como con la clave pegada).
 * 3. `key` devuelve esa clave; `forget` la borra cuando la cuenta quedó conectada.
 *
 * Imagina Whats todavía no ofrece este flujo (docs/api-publica.md §8.2 dice qué debe ofrecer): sin
 * `IGR_IMAGINA_WHATS_CLIENT_ID` el panel solo ofrece pegar la clave.
 */
final class ImaginaWhatsAuthorization
{
    public const STATE_KEY = 'imagina_whats';

    private const CACHE_PREFIX = 'igr:iw-auth:';

    public function __construct(private readonly OAuthStates $states) {}

    public static function configured(): bool
    {
        return trim((string) config('igr-messaging.imagina_whats.oauth.client_id')) !== '';
    }

    public static function callbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/oauth/imagina-whats/callback';
    }

    /** La URL de autorización de Imagina Whats para esta persona y este espacio de trabajo. */
    public function start(string $workspaceId, string $userId): string
    {
        [$verifier, $challenge] = OAuthStates::pkce();
        $state = $this->states->issue($workspaceId, $userId, self::STATE_KEY, ['code_verifier' => $verifier, 'return' => 'conexiones']);
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => (string) config('igr-messaging.imagina_whats.oauth.client_id'),
            'redirect_uri' => self::callbackUrl(),
            'scope' => implode(' ', array_merge((array) config('igr-messaging.imagina_whats.abilities'), (array) config('igr-messaging.imagina_whats.optional_abilities'))),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return self::base().(string) config('igr-messaging.imagina_whats.oauth.authorize_path', '/oauth/authorize').'?'.$query;
    }

    /**
     * Gasta el `state` (de la misma persona que empezó). Null si no es válido.
     *
     * @return array{workspace_id: string, user_id: string, payload: array<string, mixed>}|null
     */
    public function consumeState(string $state, ?string $userId): ?array
    {
        return $this->states->consume($state, self::STATE_KEY, $userId);
    }

    /**
     * Canjea el código por la clave de API y la guarda para esta persona y este espacio de trabajo. Lanza
     * `ImaginaWhatsError` si Imagina Whats no la entrega (`exchange`) o no respondió (`connection`).
     *
     * @param  array<string, mixed>  $payload  el del `state` (con `code_verifier`)
     */
    public function complete(string $workspaceId, string $userId, string $code, array $payload): void
    {
        try {
            $response = Http::asForm()->acceptJson()->timeout((int) config('igr-messaging.imagina_whats.timeout', 20))
                ->post(self::base().(string) config('igr-messaging.imagina_whats.oauth.token_path', '/oauth/token'), [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => self::callbackUrl(),
                    'client_id' => (string) config('igr-messaging.imagina_whats.oauth.client_id'),
                    'code_verifier' => (string) ($payload['code_verifier'] ?? ''),
                ]);
        } catch (ConnectionException $e) {
            throw new ImaginaWhatsError('connection', $e->getMessage());
        }
        $key = $response->json('access_token');
        if (! $response->successful() || ! is_string($key) || strlen($key) < 10 || strlen($key) > 300) {
            $error = $response->json('error');

            throw new ImaginaWhatsError('exchange', is_string($error) ? $error : 'http_'.$response->status(), $response->status());
        }
        Cache::put(self::cacheKey($workspaceId, $userId), Crypt::encryptString((string) json_encode(['key' => $key, 'ws' => $workspaceId, 'user' => $userId])),
            now()->addMinutes(max(1, (int) config('igr-messaging.imagina_whats.oauth.grant_minutes', 15))));
    }

    /** La clave autorizada de esta persona en este espacio de trabajo, si sigue vigente. */
    public function key(string $workspaceId, string $userId): ?string
    {
        $stored = Cache::get(self::cacheKey($workspaceId, $userId));
        if (! is_string($stored)) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($stored), true);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($data) || ($data['ws'] ?? null) !== $workspaceId || ($data['user'] ?? null) !== $userId) {
            return null;
        }

        return is_string($data['key'] ?? null) ? $data['key'] : null;
    }

    public function forget(string $workspaceId, string $userId): void
    {
        Cache::forget(self::cacheKey($workspaceId, $userId));
    }

    private static function cacheKey(string $workspaceId, string $userId): string
    {
        return 'ws:'.$workspaceId.':'.self::CACHE_PREFIX.hash('sha256', $userId);
    }

    private static function base(): string
    {
        return rtrim((string) config('igr-messaging.imagina_whats.url'), '/');
    }
}
