<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Support;

use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Measurement\Models\AdDestination;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Token de acceso de OAuth de Google (Data Manager y Google Ads). Con la conexión
 * de la plataforma (Conexiones con un clic) lo da ConnectionTokens, que lo renueva
 * solo; si no, sale del refresh token y el cliente OAuth pegados en el destino y
 * se guarda en caché hasta poco antes de vencer.
 */
final class GoogleAccessToken
{
    public function __construct(private readonly ConnectionTokens $connections) {}

    public function for(AdDestination $destination): string
    {
        $connection = $destination->linkedConnection();
        if ($connection !== null && ($connection->isActive() || $destination->credential('oauth_refresh_token') === null)) {
            // ConnectionError es un RuntimeException con el aviso para volver a conectar.
            return $this->connections->accessToken($connection);
        }
        $key = RedisKey::for($destination->workspace_id, 'google_token:'.$destination->id);
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $clientId = $destination->credential('oauth_client_id');
        $secret = $destination->credential('oauth_client_secret');
        $refresh = $destination->credential('oauth_refresh_token');
        if ($clientId === null || $secret === null || $refresh === null) {
            throw new RuntimeException(__('Falta autorizar la cuenta de Google de este destino. Conecta Google en Conexiones o pega un token nuevo en Anuncios y conversiones → Plataformas.'));
        }
        $response = Http::asForm()->timeout(10)->post((string) config('igr-measurement.google.oauth_token_url'), [
            'client_id' => $clientId,
            'client_secret' => $secret,
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token)) {
            // 0.69.8: una caída de Google (5xx) o el límite (429) se reintenta; solo lo demás pide volver a autorizar.
            if ($response->serverError() || $response->status() === 429) {
                throw new ConnectionError(__('Google no respondió al renovar el acceso (:status). Se reintenta solo.', ['status' => $response->status()]), 'provider');
            }
            $error = ConnectionError::code($response->json('error'));

            throw new ConnectionError(__('Google no renovó el acceso (:error). Conecta Google en Conexiones o pega un token nuevo en Anuncios y conversiones → Plataformas.', ['error' => $error ?? $response->status()]), 'expired', true, $error);
        }
        Cache::put($key, $token, max(60, (int) $response->json('expires_in', 3600) - 120));

        return $token;
    }
}
