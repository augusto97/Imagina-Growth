<?php

declare(strict_types=1);

namespace App\Domain\Connections\Providers;

use App\Domain\Connections\Data\TokenSet;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Microsoft con un solo OAuth de la plataforma (0.60.0): el calendario de Outlook o Microsoft 365 de una persona de la
 * agenda, para copiar sus citas, leer lo ocupado y crear la reunión de Microsoft Teams de cada cita en línea.
 *
 * Plataforma de identidad de Microsoft, flujo de código de autorización con `state` y PKCE S256
 * (https://learn.microsoft.com/entra/identity-platform/v2-oauth2-auth-code-flow), con el inquilino `common` y los
 * permisos delegados de Microsoft Graph `Calendars.ReadWrite` y `User.Read` más `offline_access` para el refresh token.
 * Microsoft rota el refresh token en cada renovación: se guarda el nuevo. No hay un punto para revocar el acceso de una
 * app delegada: al desconectar se borran los tokens y la persona quita la app desde su cuenta de Microsoft si quiere.
 *
 * 0.69.7, según la documentación vigente:
 * - El refresh token vence a los 90 días sin usarse (AADSTS700082): la revisión diaria lo renueva y guarda el nuevo
 *   (`ConnectionTokens::needsRenewal`), así una persona sin citas no pierde la conexión.
 * - `invalid_client` (AADSTS7000215 o 7000222: el secreto de la app venció o lo cambiaron) es de la plataforma, no de la
 *   persona: no marca la conexión como vencida, lo dice y queda en el log para quien administra.
 * - Si la empresa de la persona exige la aprobación de un administrador (AADSTS90094, 90095 o 65001), la vuelta dice
 *   `admin_consent_required` y la agenda muestra el enlace `adminConsentUrl()` para que su administrador lo apruebe.
 */
final class MicrosoftProvider implements OAuthProvider
{
    /** Prefijo con el que Microsoft devuelve a veces los permisos de Graph. */
    private const GRAPH_PREFIX = 'https://graph.microsoft.com/';

    /** Errores de la renovación que piden volver a conectar. */
    private const RECONNECT = ['invalid_grant', 'interaction_required', 'consent_required', 'unauthorized_client'];

    /** El `state` del enlace para que el administrador de la empresa apruebe la app: no es una conexión (0.69.7). */
    public const ADMIN_CONSENT_STATE = 'igr_admin_consent';

    /** AADSTS de «hace falta la aprobación de un administrador» en la vuelta de la autorización. */
    private const ADMIN_CONSENT_CODES = ['AADSTS90094', 'AADSTS90095', 'AADSTS65001'];

    public function provider(): ConnectionProvider
    {
        return ConnectionProvider::Microsoft;
    }

    public function missing(): array
    {
        $missing = [];
        foreach (['microsoft.client_id' => 'client_id', 'microsoft.client_secret' => 'client_secret'] as $setting => $key) {
            if ((string) config('igr-connections.microsoft.'.$key) === '') {
                $missing[] = $setting;
            }
        }

        return $missing;
    }

    /** @return list<string> */
    public function purposes(): array
    {
        return ['calendar'];
    }

    public function supportsPkce(): bool
    {
        return true;
    }

    /** @return list<string> */
    public static function scopes(): array
    {
        return array_values(array_map('strval', (array) config('igr-connections.microsoft.scopes')));
    }

    public function authorizationUrl(string $state, string $purpose, ?string $codeChallenge): string
    {
        return self::endpoint('authorize').'?'.http_build_query(array_filter([
            'client_id' => (string) config('igr-connections.microsoft.client_id'),
            'response_type' => 'code',
            'redirect_uri' => $this->provider()->callbackUrl(),
            'response_mode' => 'query',
            'scope' => implode(' ', self::scopes()),
            'state' => $state,
            // Que la persona elija la cuenta (la de trabajo, no la que tenga abierta por casualidad).
            'prompt' => 'select_account',
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallenge !== null ? 'S256' : null,
        ], fn ($v) => $v !== null), '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(string $code, ?string $codeVerifier): TokenSet
    {
        $response = $this->post(array_filter([
            'client_id' => (string) config('igr-connections.microsoft.client_id'),
            'client_secret' => (string) config('igr-connections.microsoft.client_secret'),
            'scope' => implode(' ', self::scopes()),
            'code' => $code,
            'redirect_uri' => $this->provider()->callbackUrl(),
            'grant_type' => 'authorization_code',
            'code_verifier' => $codeVerifier,
        ], fn ($v) => $v !== null));
        $access = $response->json('access_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            throw new ConnectionError(__('Microsoft no aceptó la autorización (:error). Vuelve a intentarlo.', ['error' => self::errorCode($response)]), 'exchange', false, self::errorCode($response));
        }
        $refresh = $response->json('refresh_token');
        if (! is_string($refresh) || $refresh === '') {
            throw new ConnectionError(__('Microsoft no entregó el acceso permanente. Vuelve a conectar y acepta todos los permisos.'), 'exchange', false, 'no_refresh_token');
        }
        $claims = self::idTokenClaims($response->json('id_token'));
        $email = $claims['email'] ?? $claims['preferred_username'] ?? null;
        $id = $claims['oid'] ?? $claims['sub'] ?? null;

        return new TokenSet(
            accessToken: $access,
            refreshToken: $refresh,
            expiresAt: CarbonImmutable::now()->addSeconds(max(60, (int) ($response->json('expires_in') ?? 3600))),
            scopes: self::normalizeScopes($response->json('scope')),
            externalId: is_string($id) ? $id : null,
            accountName: is_string($email) ? $email : null,
        );
    }

    public function refresh(OAuthConnection $connection): TokenSet
    {
        $refresh = $connection->secret('refresh_token');
        if ($refresh === null) {
            throw ConnectionError::reconnect('Microsoft');
        }
        $response = $this->post([
            'client_id' => (string) config('igr-connections.microsoft.client_id'),
            'client_secret' => (string) config('igr-connections.microsoft.client_secret'),
            'scope' => implode(' ', self::scopes()),
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]);
        $access = $response->json('access_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            if (self::errorCode($response) === 'invalid_client') {
                throw self::appCredentialsError($response);
            }
            // invalid_grant: la persona quitó el acceso, cambió la contraseña o el token venció (90 días sin uso).
            if (in_array(self::errorCode($response), self::RECONNECT, true)) {
                throw ConnectionError::reconnect('Microsoft');
            }
            throw new ConnectionError(__('Microsoft no renovó el acceso (:status). Se reintenta solo.', ['status' => $response->status()]), 'provider');
        }
        $scopes = self::normalizeScopes($response->json('scope'));

        return new TokenSet(
            accessToken: $access,
            refreshToken: is_string($response->json('refresh_token')) ? (string) $response->json('refresh_token') : $refresh,
            expiresAt: CarbonImmutable::now()->addSeconds(max(60, (int) ($response->json('expires_in') ?? 3600))),
            scopes: $scopes !== [] ? $scopes : array_values($connection->scopes ?? []),
        );
    }

    /** Microsoft no tiene cómo revocar el acceso de una app delegada desde la app: se borran los tokens locales. */
    public function revoke(OAuthConnection $connection): void {}

    /** La revisión diaria renueva con `ConnectionTokens::renew` (guarda el refresh token nuevo); esto queda por el contrato. */
    public function check(OAuthConnection $connection): void
    {
        app(ConnectionTokens::class)->renew($connection);
    }

    /**
     * Enlace para que el administrador de la empresa de la persona apruebe la app para todos (consentimiento del
     * administrador, https://learn.microsoft.com/entra/identity-platform/v2-admin-consent). Va al inquilino
     * `organizations` (con `common` no funciona) y vuelve a la misma dirección de la app, que ya está registrada.
     */
    public static function adminConsentUrl(): ?string
    {
        if ((new self)->missing() !== []) {
            return null;
        }
        $base = rtrim((string) config('igr-connections.microsoft.login_url'), '/');

        return $base.'/organizations/v2.0/adminconsent?'.http_build_query([
            'client_id' => (string) config('igr-connections.microsoft.client_id'),
            'scope' => implode(' ', array_map(fn (string $s) => self::GRAPH_PREFIX.$s, array_values(array_diff(self::scopes(), ['offline_access', 'openid', 'profile', 'email'])))),
            'redirect_uri' => ConnectionProvider::Microsoft->callbackUrl(),
            'state' => self::ADMIN_CONSENT_STATE,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** ¿La vuelta con error dice que hace falta la aprobación de un administrador de la empresa? */
    public static function needsAdminConsent(mixed $description): bool
    {
        return in_array(self::aadsts($description), self::ADMIN_CONSENT_CODES, true);
    }

    /** El primer código AADSTS de un texto de error de Microsoft (sin el resto, que puede traer datos de la cuenta). */
    public static function aadsts(mixed $text): ?string
    {
        return is_string($text) && preg_match('/AADSTS\d{4,9}/', $text, $m) === 1 ? $m[0] : null;
    }

    /** El secreto de la app de la plataforma venció o no es el de Entra ID: no es culpa de la persona. */
    private static function appCredentialsError(Response $response): ConnectionError
    {
        Log::error('igr.connections.microsoft_app_invalid', ['aadsts' => self::aadsts($response->json('error_description'))]);

        return new ConnectionError(__('La app de Microsoft de la plataforma no tiene un secreto válido (venció o lo cambiaron). Quien administra la plataforma crea uno nuevo en Entra ID → Registros de aplicaciones → Certificados y secretos y lo pega en Plataforma → Ajustes → Microsoft. La conexión sigue y se reintenta sola.'), 'not_configured', false, 'invalid_client');
    }

    /** `authorize` o `token` del inquilino configurado (`common` por defecto). */
    private static function endpoint(string $action): string
    {
        $tenant = (string) config('igr-connections.microsoft.tenant') ?: 'common';

        return rtrim((string) config('igr-connections.microsoft.login_url'), '/').'/'.rawurlencode($tenant).'/oauth2/v2.0/'.$action;
    }

    /** @param array<string, string> $form */
    private function post(array $form): Response
    {
        try {
            return Http::asForm()->acceptJson()->timeout(10)->post(self::endpoint('token'), $form);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con Microsoft. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
    }

    private static function errorCode(Response $response): string
    {
        $error = $response->json('error');

        return is_string($error) ? $error : (string) $response->status();
    }

    /**
     * Los permisos concedidos con el nombre de la configuración: Microsoft los devuelve a veces con el prefijo de Graph
     * o con otras mayúsculas.
     *
     * @return list<string>
     */
    public static function normalizeScopes(mixed $scope): array
    {
        if (! is_string($scope)) {
            return [];
        }
        $known = [];
        foreach (self::scopes() as $s) {
            $known[mb_strtolower($s)] = $s;
        }
        $out = [];
        foreach (array_filter(explode(' ', $scope), fn (string $s) => $s !== '') as $s) {
            $name = str_starts_with(mb_strtolower($s), self::GRAPH_PREFIX) ? substr($s, strlen(self::GRAPH_PREFIX)) : $s;
            $out[] = $known[mb_strtolower($name)] ?? $name;
        }

        return array_values(array_unique($out));
    }

    /**
     * Datos del id_token (correo y `oid`). Llega directo del endpoint de tokens de Microsoft por TLS, así que no hace
     * falta validar la firma para mostrar la cuenta (OpenID Connect Core §3.1.3.7).
     *
     * @return array<string, mixed>
     */
    private static function idTokenClaims(mixed $idToken): array
    {
        if (! is_string($idToken) || substr_count($idToken, '.') !== 2) {
            return [];
        }
        $payload = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/'), true), true);

        return is_array($payload) ? $payload : [];
    }
}
