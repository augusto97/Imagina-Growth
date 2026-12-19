<?php

declare(strict_types=1);

namespace App\Domain\Connections\Providers;

use App\Domain\Connections\Data\TokenSet;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * TikTok API for Business (v1.3): el anunciante autoriza en `/portal/auth`, la vuelta trae `auth_code` y se canjea
 * en `POST /oauth2/access_token/` (JSON con app_id, secret y auth_code) por un token de largo plazo que no vence
 * hasta que se revoca (`POST /oauth2/revoke_token/`).
 * https://business-api.tiktok.com/portal/docs/obtain-a-long-term-access-token/v1.3
 * https://business-api.tiktok.com/portal/docs/revoke-a-long-term-access-token/v1.3
 * Las respuestas vienen como `{code, message, data}` con `code = 0` si todo salió bien.
 */
final class TikTokProvider implements OAuthProvider
{
    public function provider(): ConnectionProvider
    {
        return ConnectionProvider::TikTok;
    }

    public function missing(): array
    {
        $missing = [];
        foreach (['tiktok.app_id' => 'app_id', 'tiktok.app_secret' => 'app_secret'] as $setting => $key) {
            if ((string) config('igr-connections.tiktok.'.$key) === '') {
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

    public function authorizationUrl(string $state, string $purpose, ?string $codeChallenge): string
    {
        return (string) config('igr-connections.tiktok.auth_url').'?'.http_build_query([
            'app_id' => (string) config('igr-connections.tiktok.app_id'),
            'state' => $state,
            'redirect_uri' => $this->provider()->callbackUrl(),
        ]);
    }

    public function exchange(string $code, ?string $codeVerifier): TokenSet
    {
        $response = $this->call('post', 'oauth2/access_token/', [
            'app_id' => (string) config('igr-connections.tiktok.app_id'),
            'secret' => (string) config('igr-connections.tiktok.app_secret'),
            'auth_code' => $code,
        ]);
        $token = $response->json('data.access_token');
        if (! self::ok($response) || ! is_string($token) || $token === '') {
            // 0.69.7: el código de TikTok dice qué revisar (`connections.detailBy.tiktok.*` en la SPA).
            $detail = match ((int) $response->json('code', 0)) {
                40110, 40115 => 'invalid_grant',
                40101, 40113 => 'invalid_client',
                40124 => 'developer_not_approved',
                default => null,
            };
            throw new ConnectionError(__('TikTok no aceptó la autorización: :msg', ['msg' => self::errorMessage($response)]), 'exchange', false, $detail);
        }

        return new TokenSet(
            accessToken: $token,
            scopes: array_values(array_map('strval', (array) $response->json('data.scope', []))),
            assets: ['advertiser_ids' => array_values(array_map('strval', (array) $response->json('data.advertiser_ids', [])))],
        );
    }

    public function refresh(OAuthConnection $connection): TokenSet
    {
        throw ConnectionError::reconnect('TikTok');
    }

    public function revoke(OAuthConnection $connection): void
    {
        $token = $connection->secret('access_token');
        if ($token !== null) {
            $this->call('post', 'oauth2/revoke_token/', [
                'app_id' => (string) config('igr-connections.tiktok.app_id'),
                'secret' => (string) config('igr-connections.tiktok.app_secret'),
                'access_token' => $token,
            ], $token);
        }
    }

    public function check(OAuthConnection $connection): void
    {
        $token = $connection->secret('access_token') ?? throw ConnectionError::reconnect('TikTok');
        $response = $this->advertisers($token);
        if (! self::ok($response)) {
            // Solo el token vencido, vacío, inválido o de otro usuario pide volver a conectar (apéndice «Return codes»,
            // 0.69.7). Antes cualquier 40001–40199 cerraba la conexión, también un límite de peticiones (40100).
            $code = (int) $response->json('code', 0);
            if ($response->status() === 401 || in_array($code, ErrorTranslator::TIKTOK_TOKEN_CODES, true)) {
                throw ConnectionError::reconnect('TikTok');
            }
            if (in_array($code, [40101, 40113], true)) {
                throw new ConnectionError(__('TikTok no reconoce el App ID o el Secret de la plataforma. Quien la administra los revisa en Plataforma → Ajustes → TikTok. La conexión sigue.'), 'not_configured', false, 'invalid_client');
            }
            throw new ConnectionError(self::errorMessage($response), 'provider');
        }
    }

    /** Anunciantes que autorizaron la app: GET /oauth2/advertiser/get/. */
    public function advertisers(string $token): Response
    {
        return $this->call('get', 'oauth2/advertiser/get/', [
            'app_id' => (string) config('igr-connections.tiktok.app_id'),
            'secret' => (string) config('igr-connections.tiktok.app_secret'),
        ], $token);
    }

    /** @param array<string, mixed> $data */
    public function call(string $method, string $path, array $data, ?string $token = null): Response
    {
        $url = rtrim((string) config('igr-connections.tiktok.api_url'), '/').'/'.ltrim($path, '/');
        try {
            $request = Http::acceptJson()->timeout(15);
            if ($token !== null) {
                $request = $request->withHeaders(['Access-Token' => $token]);
            }

            return $method === 'get' ? $request->get($url, $data) : $request->asJson()->post($url, $data);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con TikTok. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
    }

    public static function ok(Response $response): bool
    {
        return $response->successful() && (int) $response->json('code', -1) === 0;
    }

    public static function errorMessage(Response $response): string
    {
        $message = $response->json('message');
        $code = (int) $response->json('code', 0);
        $text = is_string($message) && $message !== '' ? mb_substr($message, 0, 200) : __('TikTok respondió :status', ['status' => $response->status()]);

        // El código va con el texto para que soporte lo busque en el apéndice de TikTok (0.69.7).
        return $code > 0 ? $text.' ('.$code.')' : $text;
    }
}
