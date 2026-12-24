<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Login;

use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Support\Net\SafeUrl;
use SensitiveParameter;

/**
 * Quiénes somos para el servidor donde se entra con la cuenta de una app, y el canje y la renovación del permiso (0.90.0). Nos identificamos con un
 * documento que publicamos (`/oauth/apps/client.json`) si lo acepta y nuestro panel es público; si no, nos registramos ahí mismo. Siempre con PKCE
 * y diciendo para qué app es el permiso (`resource`).
 */
final class LoginClient
{
    private const TOKEN_MAX = 16 * 1024;

    public static function callback(): string
    {
        return rtrim((string) config('app.url'), '/').'/oauth/apps/callback';
    }

    public static function document(): string
    {
        return rtrim((string) config('app.url'), '/').'/oauth/apps/client.json';
    }

    /** @return array<string, mixed> lo que publicamos y lo que mandamos al registrarnos */
    public static function about(): array
    {
        return ['client_name' => LegalPages::brandName(), 'client_uri' => rtrim((string) config('app.url'), '/'), 'redirect_uris' => [self::callback()],
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'application_type' => 'web'];
    }

    /**
     * @return array{client_id: string, client_secret: string|null, auth_method: string}
     *
     * @throws AppError `no_login` si no hay cómo
     */
    public static function register(LoginServer $server, Deadline $deadline): array
    {
        if ($server->readsOurDocument && str_starts_with(self::document(), 'https://') && SafeUrl::problem(self::document()) === null) {
            return ['client_id' => self::document(), 'client_secret' => null, 'auth_method' => 'none'];
        }
        if ($server->registrationEndpoint === null) {
            throw new AppError('no_login');
        }
        $method = 'none';
        foreach ($server->authMethods !== [] ? ['none', 'client_secret_post', 'client_secret_basic'] : [] as $candidate) {
            if (in_array($candidate, $server->authMethods, true)) {
                $method = $candidate;
                break;
            }
        }
        $answer = LoginHttp::post($server->registrationEndpoint, self::about() + ['token_endpoint_auth_method' => $method] + ($server->scope !== null ? ['scope' => $server->scope] : []), $deadline, json: true);
        $id = $answer['json']['client_id'] ?? null;
        if ($answer['status'] >= 300 || ! is_string($id) || $id === '') {
            throw new AppError('no_login', $answer['status']);
        }
        $secret = $answer['json']['client_secret'] ?? null;
        $given = $answer['json']['token_endpoint_auth_method'] ?? null;

        return ['client_id' => $id, 'client_secret' => is_string($secret) && $secret !== '' ? $secret : null,
            'auth_method' => in_array($given, ['none', 'client_secret_post', 'client_secret_basic'], true) ? $given : $method];
    }

    /** A dónde se manda a la persona. */
    public static function authorizeUrl(LoginServer $server, string $clientId, string $state, string $challenge): string
    {
        $url = explode('#', $server->authorizationEndpoint, 2)[0];

        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query(array_filter([
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::callback(), 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
            'resource' => $server->resource, 'scope' => $server->scope,
        ], fn (?string $v): bool => $v !== null), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, mixed>  $login  `token_endpoint`, `client_id`, `client_secret`, `auth_method` y `resource`
     * @return array{access_token: string, refresh_token: string|null, expires_in: int|null}
     */
    public static function exchange(#[SensitiveParameter] array $login, #[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier, Deadline $deadline): array
    {
        return self::token($login, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::callback(), 'code_verifier' => $verifier], $deadline);
    }

    /**
     * @param  array<string, mixed>  $login
     * @return array{access_token: string, refresh_token: string|null, expires_in: int|null}
     *
     * @throws AppError `auth` si ya no vale: hay que volver a entrar
     */
    public static function renew(#[SensitiveParameter] array $login, #[SensitiveParameter] string $refreshToken, Deadline $deadline): array
    {
        return self::token($login, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken], $deadline);
    }

    /**
     * Le dice que ya no usamos ese permiso. Si no contesta, se vence solo.
     *
     * @param  array<string, mixed>  $login
     */
    public static function revoke(#[SensitiveParameter] array $login, #[SensitiveParameter] string $token, Deadline $deadline): void
    {
        $where = $login['revoke_endpoint'] ?? null;
        if (is_string($where) && $where !== '') {
            try {
                self::ask($where, $login, ['token' => $token], $deadline);
            } catch (AppError) {
                // Ya no tenemos la clave: es lo que importa.
            }
        }
    }

    /**
     * @param  array<string, mixed>  $login
     * @param  array<string, string>  $data
     * @return array{access_token: string, refresh_token: string|null, expires_in: int|null}
     */
    private static function token(#[SensitiveParameter] array $login, #[SensitiveParameter] array $data, Deadline $deadline): array
    {
        $answer = self::ask((string) ($login['token_endpoint'] ?? ''), $login, $data + (is_string($login['resource'] ?? null) ? ['resource' => $login['resource']] : []), $deadline);
        $status = $answer['status'];
        $token = $answer['json']['access_token'] ?? null;
        if ($status >= 200 && $status < 300 && is_string($token) && $token !== '' && strlen($token) <= self::TOKEN_MAX) {
            $refresh = $answer['json']['refresh_token'] ?? null;
            $seconds = $answer['json']['expires_in'] ?? null;

            return ['access_token' => $token, 'refresh_token' => is_string($refresh) && $refresh !== '' && strlen($refresh) <= self::TOKEN_MAX ? $refresh : null,
                'expires_in' => is_numeric($seconds) && (int) $seconds > 0 ? (int) $seconds : null];
        }
        throw new AppError(match (true) {
            $status === 429 => 'busy', $status >= 500 => 'http_5xx', $status >= 300 && $status < 400 => 'moved', default => 'auth',
        }, $status);
    }

    /**
     * @param  array<string, mixed>  $login
     * @param  array<string, string>  $data
     * @return array{status: int, json: array<string, mixed>}
     */
    private static function ask(string $url, #[SensitiveParameter] array $login, #[SensitiveParameter] array $data, Deadline $deadline): array
    {
        $id = (string) ($login['client_id'] ?? '');
        $secret = is_string($login['client_secret'] ?? null) ? $login['client_secret'] : null;
        $basic = $secret !== null && ($login['auth_method'] ?? null) === 'client_secret_basic';

        return LoginHttp::post($url, $data + ($basic ? [] : ['client_id' => $id]) + ($secret !== null && ! $basic ? ['client_secret' => $secret] : []), $deadline, basic: $basic ? [$id, $secret] : null);
    }
}
