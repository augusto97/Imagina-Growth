<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Conectar los productos de Imagina sin copiar el token (0.34.0, revisión de módulos A14; docs/api-publica.md §8.1): el
 * hub es el servidor de autorización de OAuth 2.1 de sus productos, que son clientes públicos con PKCE (RFC 6749,
 * RFC 7636, RFC 9700). El `client_id` es la clave del producto en `EcosystemPresets` y no hay secreto: lo que amarra el
 * código a quien lo pidió es el desafío S256, siempre obligatorio.
 *
 * - `request()` valida lo que trae el producto. La URL de vuelta debe ser https y del producto (0.67.0, auditoría C6):
 *   una de sus URL exactas (`igr.api.ecosystem.redirect_uris.{producto}`) o, sin ellas, en uno de sus dominios
 *   (`productHosts`): el de su URL de «Conectar», `<producto>.<dominio>` o el dominio mismo de
 *   `igr.api.ecosystem.redirect_hosts`. Ya no sirve cualquier subdominio: quien tomara `algo.imaginalaweb.com` recibía
 *   el código. Con una que no sirve, el hub nunca redirige a ella. El webhook, si viene, también va a un dominio del
 *   producto, y la pantalla de consentimiento lo muestra.
 * - `issue()` deja el código (hash en `ecosystem_auth_codes`, lo demás cifrado; vence en `code_minutes`).
 * - `redeem()` lo canjea una sola vez (se borra antes de mirar el resto) con el mismo producto, la misma URL de vuelta
 *   y el verificador cuyo S256 es el desafío.
 */
final class EcosystemAuthorization
{
    /** @var list<string> */
    public const PARAMS = ['client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'webhook_url'];

    /**
     * Valida la petición de autorización. Con un producto o una URL de vuelta que no sirven devuelve `error` sin
     * `redirect` (no se vuelve a esa URL); con lo demás mal, el error va de vuelta al producto (`redirect`).
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: true, preset: string, redirect_uri: string, state: string|null, challenge: string, webhook_url: string|null}|array{ok: false, error: string, redirect: string|null, state: string|null}
     */
    public static function request(array $input): array
    {
        $preset = is_string($input['client_id'] ?? null) ? $input['client_id'] : '';
        $redirect = is_string($input['redirect_uri'] ?? null) ? $input['redirect_uri'] : '';
        $state = is_string($input['state'] ?? null) && $input['state'] !== '' ? $input['state'] : null;
        if (! isset(EcosystemPresets::ALL[$preset])) {
            return ['ok' => false, 'error' => 'invalid_client', 'redirect' => null, 'state' => $state];
        }
        if (! self::allowedRedirect($redirect, $preset)) {
            return ['ok' => false, 'error' => 'invalid_redirect_uri', 'redirect' => null, 'state' => $state];
        }
        $challenge = is_string($input['code_challenge'] ?? null) ? $input['code_challenge'] : '';
        $method = $input['code_challenge_method'] ?? null;
        $webhook = is_string($input['webhook_url'] ?? null) && $input['webhook_url'] !== '' ? $input['webhook_url'] : null;
        $badState = $state !== null && strlen($state) > 500;
        $badWebhook = $webhook !== null && (strlen($webhook) > 500 || filter_var($webhook, FILTER_VALIDATE_URL) === false || ! self::allowedWebhook($webhook, $preset));
        if ($method !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1 || $badState || $badWebhook) {
            return ['ok' => false, 'error' => 'invalid_request', 'redirect' => $redirect, 'state' => $badState ? null : $state];
        }

        return ['ok' => true, 'preset' => $preset, 'redirect_uri' => $redirect, 'state' => $state, 'challenge' => $challenge, 'webhook_url' => $webhook];
    }

    /** https, sin usuario ni fragmento, y del producto: una de sus URL exactas o, sin ellas, en uno de sus dominios. */
    public static function allowedRedirect(string $uri, string $preset): bool
    {
        if (strlen($uri) > 500 || self::httpsHost($uri) === null) {
            return false;
        }
        $exact = self::redirectUris($preset);
        if ($exact !== []) {
            return in_array($uri, $exact, true);
        }

        return in_array(self::httpsHost($uri), self::productHosts($preset), true);
    }

    /** El webhook del producto: https y en uno de sus dominios (no a cualquier servidor que diga el enlace). */
    public static function allowedWebhook(string $url, string $preset): bool
    {
        $host = self::httpsHost($url);

        return $host !== null && in_array($host, self::productHosts($preset), true);
    }

    /**
     * Los dominios del producto: los de sus URL de vuelta exactas si las tiene; si no, el de su URL de «Conectar» y,
     * por cada dominio de `redirect_hosts`, el dominio mismo y `<producto>.<dominio>` (sin otros subdominios).
     *
     * @return list<string>
     */
    public static function productHosts(string $preset): array
    {
        $exact = self::redirectUris($preset);
        if ($exact !== []) {
            return array_values(array_unique(array_filter(array_map(self::httpsHost(...), $exact), fn (?string $h) => $h !== null)));
        }
        $hosts = [];
        $connect = config('igr.api.ecosystem.connect_urls.'.$preset);
        if (is_string($connect) && ($host = self::httpsHost($connect)) !== null) {
            $hosts[] = $host;
        }
        foreach (self::redirectHosts() as $domain) {
            $hosts[] = $domain;
            $hosts[] = $preset.'.'.$domain;
        }

        return array_values(array_unique($hosts));
    }

    /**
     * Las URL de vuelta exactas del producto (`IGR_ECOSYSTEM_<PRODUCTO>_REDIRECT_URIS`, separadas por comas).
     *
     * @return list<string>
     */
    public static function redirectUris(string $preset): array
    {
        $uris = config('igr.api.ecosystem.redirect_uris.'.$preset);
        if (is_string($uris)) {
            $uris = explode(',', $uris);
        }

        return array_values(array_filter(array_map(fn ($u) => trim((string) $u), (array) $uris), fn (string $u) => $u !== '' && self::httpsHost($u) !== null));
    }

    /** El host en minúsculas de una URL https sin usuario ni fragmento, o null. */
    private static function httpsHost(string $url): ?string
    {
        if ($url === '' || strlen($url) > 500) {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host !== '' ? $host : null;
    }

    /** @return list<string> */
    public static function redirectHosts(): array
    {
        $hosts = (array) config('igr.api.ecosystem.redirect_hosts', []);

        return array_values(array_filter(array_map(fn ($h) => strtolower(trim((string) $h, " .\t\n")), $hosts), fn (string $h) => $h !== '' && str_contains($h, '.')));
    }

    /**
     * Agrega los parámetros a la URL de vuelta, conservando su consulta.
     *
     * @param  array<string, string|null>  $params
     */
    public static function redirectWith(string $uri, array $params): string
    {
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '');

        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** El código de un solo uso para esta persona, este espacio de trabajo y este producto. */
    public function issue(string $workspaceId, string $userId, string $preset, string $redirectUri, string $challenge, ?string $webhookUrl): string
    {
        DB::table('ecosystem_auth_codes')->where('expires_at', '<', now())->delete();
        $code = self::base64url(random_bytes(32));
        DB::table('ecosystem_auth_codes')->insert([
            'id' => hash('sha256', $code),
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'preset' => $preset,
            'payload' => Crypt::encryptString((string) json_encode(['redirect_uri' => $redirectUri, 'challenge' => $challenge, 'webhook_url' => $webhookUrl])),
            'expires_at' => now()->addMinutes(max(1, (int) config('igr.api.ecosystem.code_minutes', 10))),
        ]);

        return $code;
    }

    /**
     * Canjea el código. Null si no existe, ya se usó, venció o no cuadra el producto, la URL de vuelta o el verificador.
     *
     * @return array{workspace_id: string, user_id: string, webhook_url: string|null}|null
     */
    public function redeem(string $code, string $preset, string $redirectUri, string $verifier): ?array
    {
        if ($code === '' || strlen($code) > 200) {
            return null;
        }
        $id = hash('sha256', $code);
        $row = DB::table('ecosystem_auth_codes')->where('id', $id)->first();
        // Se borra antes de mirar el resto: un código equivocado tampoco se puede volver a intentar.
        if ($row === null || DB::table('ecosystem_auth_codes')->where('id', $id)->delete() !== 1) {
            return null;
        }
        if (now()->greaterThan((string) $row->expires_at) || ! hash_equals((string) $row->preset, $preset)) {
            return null;
        }
        try {
            $payload = json_decode(Crypt::decryptString((string) $row->payload), true);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($payload) || ! hash_equals((string) ($payload['redirect_uri'] ?? ''), $redirectUri)) {
            return null;
        }
        // RFC 7636 §4.1: 43 a 128 caracteres sin reservar.
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1 || ! hash_equals((string) ($payload['challenge'] ?? ''), self::base64url(hash('sha256', $verifier, true)))) {
            return null;
        }

        return [
            'workspace_id' => (string) $row->workspace_id,
            'user_id' => (string) $row->user_id,
            'webhook_url' => is_string($payload['webhook_url'] ?? null) ? $payload['webhook_url'] : null,
        ];
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
