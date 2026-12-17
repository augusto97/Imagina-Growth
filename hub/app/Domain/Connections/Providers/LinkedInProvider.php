<?php

declare(strict_types=1);

namespace App\Domain\Connections\Providers;

use App\Domain\Connections\Assets\LinkedInAssets;
use App\Domain\Connections\Data\TokenSet;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * LinkedIn con un solo OAuth de la plataforma (0.66.0): leads de formularios de anuncios (Lead Sync API), conversiones
 * (Conversions API) y, para el módulo de comentarios, la página de empresa (Community Management API).
 *
 * OAuth 2.0 de tres pasos (https://learn.microsoft.com/linkedin/shared/authentication/authorization-code-flow): la
 * persona autoriza en `/oauth/v2/authorization` con `state`, la vuelta trae `code` y se canjea en `/oauth/v2/accessToken`.
 * El token de acceso dura 60 días y el refresh token 365 días contados desde la primera autorización: renovar no
 * alarga ese año (https://learn.microsoft.com/linkedin/shared/authentication/programmatic-refresh-tokens). Al año hay
 * que volver a conectar; el aviso sale 7 días y 1 día antes (ConnectionAlerts).
 *
 * Permisos: cada producto de la app concede los suyos y la persona acepta todos o ninguno. Si un producto todavía no
 * está aprobado, LinkedIn vuelve con `unauthorized_scope_error` y el nombre del permiso: el callback repite la
 * autorización sin ese permiso (`without`) y la conexión sirve para lo demás, diciendo en palabras qué falta.
 * LinkedIn no documenta PKCE para apps web: va solo con `state`. Tampoco hay cómo revocar el acceso desde la app
 * [verificar]: al desconectar se borran los tokens y la persona puede quitar la app en LinkedIn.
 */
final class LinkedInProvider implements OAuthProvider
{
    /** Producto de la app de LinkedIn que concede cada uso (nombres exactos de la pestaña «Products»). */
    public const PRODUCTS = [
        'ads' => 'Advertising API',
        'pages' => 'Advertising API',
        'leads' => 'Lead Sync API',
        'conversions' => 'Conversions API',
        'comments' => 'Community Management API',
    ];

    /** Errores del canje o la renovación que piden volver a conectar. */
    private const RECONNECT = ['invalid_request', 'invalid_grant', 'invalid_client', 'unauthorized_client'];

    public function provider(): ConnectionProvider
    {
        return ConnectionProvider::LinkedIn;
    }

    public function missing(): array
    {
        $missing = [];
        foreach (['linkedin.client_id' => 'client_id', 'linkedin.client_secret' => 'client_secret'] as $setting => $key) {
            if ((string) config('igr-connections.linkedin.'.$key) === '') {
                $missing[] = $setting;
            }
        }

        return $missing;
    }

    /** @return list<string> */
    public function purposes(): array
    {
        return ['business'];
    }

    public function supportsPkce(): bool
    {
        return false;
    }

    /**
     * Los permisos que se piden, en orden, sin los que LinkedIn ya rechazó en esta conexión.
     *
     * @param  list<string>  $without
     * @return list<string>
     */
    public static function scopes(array $without = []): array
    {
        $all = [];
        foreach ((array) config('igr-connections.linkedin.scopes') as $group) {
            foreach ((array) $group as $scope) {
                $all[] = (string) $scope;
            }
        }

        return array_values(array_diff(array_unique($all), $without));
    }

    /** @return list<string> los permisos de un uso (`ads`, `pages`, `leads`, `conversions`, `comments`) */
    public static function scopesFor(string $use): array
    {
        return array_values(array_map('strval', (array) config('igr-connections.linkedin.scopes.'.$use, [])));
    }

    /**
     * Los usos que la conexión tiene, según los permisos concedidos.
     *
     * @param  list<string>  $granted
     * @return array<string, bool>
     */
    public static function uses(array $granted): array
    {
        $out = [];
        foreach (array_keys((array) config('igr-connections.linkedin.scopes')) as $use) {
            $need = self::scopesFor((string) $use);
            $out[(string) $use] = $need !== [] && array_diff($need, $granted) === [];
        }

        return $out;
    }

    /**
     * Los productos que le faltan a la app para lo que no se concedió (sin repetir), en el orden de la configuración.
     *
     * @param  list<string>  $granted
     * @return list<array{use: string, product: string}>
     */
    public static function missingProducts(array $granted): array
    {
        $out = [];
        foreach (self::uses($granted) as $use => $ok) {
            if (! $ok && $use !== 'ads') {
                $out[] = ['use' => $use, 'product' => self::PRODUCTS[$use] ?? $use];
            }
        }

        return $out;
    }

    /**
     * El permiso que LinkedIn rechazó en la vuelta (`unauthorized_scope_error`), sacado del `error_description`
     * («Scope "r_x" is not authorized for your application»), o null si no se entiende.
     */
    public static function deniedScope(mixed $description): ?string
    {
        if (! is_string($description)) {
            return null;
        }

        return preg_match('/scope\W+([a-z][a-z_]{2,60})\b/i', $description, $m) === 1 && in_array($m[1], self::scopes(), true) ? $m[1] : null;
    }

    /** @param list<string> $without permisos que LinkedIn ya rechazó (no se vuelven a pedir) */
    public function authorizationUrl(string $state, string $purpose, ?string $codeChallenge, array $without = []): string
    {
        return (string) config('igr-connections.linkedin.auth_url').'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => (string) config('igr-connections.linkedin.client_id'),
            'redirect_uri' => $this->provider()->callbackUrl(),
            'state' => $state,
            'scope' => implode(' ', self::scopes($without)),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(string $code, ?string $codeVerifier): TokenSet
    {
        $response = $this->post([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => (string) config('igr-connections.linkedin.client_id'),
            'client_secret' => (string) config('igr-connections.linkedin.client_secret'),
            'redirect_uri' => $this->provider()->callbackUrl(),
        ]);
        $access = $response->json('access_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            throw new ConnectionError(__('LinkedIn no aceptó la autorización (:error). Vuelve a intentarlo.', ['error' => self::errorCode($response)]), 'exchange', false, self::errorCode($response));
        }
        $scopes = self::parseScopes($response->json('scope'));
        if (! in_array('r_ads', $scopes, true)) {
            throw new ConnectionError(__('La app de LinkedIn todavía no tiene aprobado ningún producto de anuncios (Advertising API, Lead Sync API o Conversions API). Pídelo en LinkedIn Developers → tu app → Products.'), 'scopes', false, 'unauthorized_scope_error');
        }
        $refresh = $response->json('refresh_token');
        $refreshIn = (int) ($response->json('refresh_token_expires_in') ?? 0);
        $problem = null;
        try {
            $found = app(LinkedInAssets::class)->discover($access, $scopes);
        } catch (ConnectionError $e) {
            // La conexión se guarda igual: la lista se vuelve a pedir desde Conexiones.
            $found = ['ad_accounts' => [], 'pages' => []];
            $problem = $e->getMessage();
        }
        $linkedin = $found + [
            'assets_error' => $problem,
            // Si la persona tiene una sola cuenta o una sola página, queda elegida.
            'ad_account' => count($found['ad_accounts']) === 1 ? $found['ad_accounts'][0]['urn'] : null,
            'page' => count($found['pages']) === 1 ? $found['pages'][0]['urn'] : null,
            'refresh_expires_at' => is_string($refresh) && $refreshIn > 0 ? CarbonImmutable::now()->addSeconds($refreshIn)->toIso8601String() : null,
        ];

        return new TokenSet(
            accessToken: $access,
            refreshToken: is_string($refresh) && $refresh !== '' ? $refresh : null,
            expiresAt: CarbonImmutable::now()->addSeconds(max(60, (int) ($response->json('expires_in') ?? 5_184_000))),
            scopes: $scopes,
            accountName: LinkedInAssets::label($linkedin),
            assets: ['linkedin' => $linkedin],
        );
    }

    public function refresh(OAuthConnection $connection): TokenSet
    {
        $refresh = $connection->secret('refresh_token');
        if ($refresh === null) {
            throw ConnectionError::reconnect('LinkedIn');
        }
        $response = $this->post([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => (string) config('igr-connections.linkedin.client_id'),
            'client_secret' => (string) config('igr-connections.linkedin.client_secret'),
        ]);
        $access = $response->json('access_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            // invalid_request: «The provided authorization grant or refresh token is invalid, expired or revoked».
            if ($response->status() === 400 || $response->status() === 401 || in_array(self::errorCode($response), self::RECONNECT, true)) {
                throw ConnectionError::reconnect('LinkedIn');
            }
            throw new ConnectionError(__('LinkedIn no renovó el acceso (:status). Se reintenta solo.', ['status' => $response->status()]), 'provider');
        }
        $scopes = self::parseScopes($response->json('scope'));

        return new TokenSet(
            accessToken: $access,
            refreshToken: is_string($response->json('refresh_token')) && $response->json('refresh_token') !== '' ? (string) $response->json('refresh_token') : $refresh,
            expiresAt: CarbonImmutable::now()->addSeconds(max(60, (int) ($response->json('expires_in') ?? 5_184_000))),
            scopes: $scopes !== [] ? $scopes : array_values($connection->scopes ?? []),
        );
    }

    /** LinkedIn no documenta cómo revocar el acceso desde la app [verificar]: se borran los tokens en el hub. */
    public function revoke(OAuthConnection $connection): void {}

    /**
     * ¿El token sigue vivo? `POST /oauth/v2/introspectToken` dice `active` y los permisos que tiene, sin gastar el
     * límite de la API de anuncios. https://learn.microsoft.com/linkedin/shared/authentication/token-introspection
     */
    public function check(OAuthConnection $connection): void
    {
        $token = $connection->secret('access_token') ?? throw ConnectionError::reconnect('LinkedIn');
        try {
            $response = Http::asForm()->acceptJson()->timeout(10)->post((string) config('igr-connections.linkedin.introspect_url'), [
                'client_id' => (string) config('igr-connections.linkedin.client_id'),
                'client_secret' => (string) config('igr-connections.linkedin.client_secret'),
                'token' => $token,
            ]);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con LinkedIn. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
        if (! $response->successful()) {
            throw new ConnectionError(__('LinkedIn no respondió la revisión del acceso (:status).', ['status' => $response->status()]), 'provider');
        }
        if ($response->json('active') !== true) {
            // Vencido el de acceso pero con refresh token: lo renueva la revisión diaria; si no, a reconectar.
            if ($connection->secret('refresh_token') !== null && $response->json('status') === 'expired') {
                throw new ConnectionError(__('El acceso a LinkedIn venció y se renueva solo.'), 'provider');
            }
            throw ConnectionError::reconnect('LinkedIn');
        }
    }

    /**
     * Los permisos concedidos: LinkedIn los devuelve separados por comas (o espacios).
     *
     * @return list<string>
     */
    public static function parseScopes(mixed $scope): array
    {
        if (! is_string($scope)) {
            return [];
        }

        return array_values(array_unique(array_filter(preg_split('/[\s,]+/', $scope) ?: [], fn (string $s) => $s !== '')));
    }

    /** @param array<string, string> $form */
    private function post(array $form): Response
    {
        try {
            return Http::asForm()->acceptJson()->timeout(15)->post((string) config('igr-connections.linkedin.token_url'), $form);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con LinkedIn. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
    }

    private static function errorCode(Response $response): string
    {
        $error = $response->json('error');

        return is_string($error) ? $error : (string) $response->status();
    }
}
