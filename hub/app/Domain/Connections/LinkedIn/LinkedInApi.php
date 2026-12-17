<?php

declare(strict_types=1);

namespace App\Domain\Connections\LinkedIn;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la API REST de LinkedIn Marketing (`https://api.linkedin.com/rest`, 0.66.0). Toda llamada lleva el token
 * vigente de la conexión (ConnectionTokens lo renueva con el refresh token), `LinkedIn-Version` y el protocolo Rest.li
 * 2.0.0. https://learn.microsoft.com/linkedin/marketing/versioning
 *
 * Las URN van codificadas dentro de los parámetros de Rest.li (`(sponsoredAccount:urn%3Ali%3AsponsoredAccount%3A1)`):
 * por eso la consulta se arma a mano y no con `http_build_query`.
 */
class LinkedInApi
{
    /**
     * Versión de la API de LinkedIn Marketing (AAAAMM), la única fuente de verdad. 202611 es la última publicada (nov
     * 2026); LinkedIn mantiene cada versión al menos un año.
     */
    public const VERSION = '202611';

    public function __construct(private readonly ConnectionTokens $tokens) {}

    /** @param array<string, string|int> $query ya codificado para Rest.li cuando hace falta */
    public function get(OAuthConnection $connection, string $path, array $query = []): Response
    {
        return $this->send($connection, 'get', $path, $query);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string|int>  $query
     * @param  array<string, string>  $headers
     */
    public function post(OAuthConnection $connection, string $path, array $body, array $query = [], array $headers = []): Response
    {
        return $this->send($connection, 'post', $path, $query, $body, $headers);
    }

    public function delete(OAuthConnection $connection, string $path): Response
    {
        return $this->send($connection, 'delete', $path);
    }

    /** URN codificada para ir dentro de un parámetro de Rest.li o de la ruta. */
    public static function urn(string $urn): string
    {
        return rawurlencode($urn);
    }

    /** El ID numérico de una URN (`urn:li:sponsoredAccount:123` → `123`), o null. */
    public static function idOf(mixed $urn): ?string
    {
        if (is_int($urn)) {
            return (string) $urn;
        }
        if (! is_string($urn)) {
            return null;
        }

        return preg_match('/(?:^|:)(\d{1,30})$/', $urn, $m) === 1 ? $m[1] : null;
    }

    /** El mensaje de error de LinkedIn en palabras (`message` y `serviceErrorCode`), sin datos de la cuenta. */
    public static function message(Response $response): string
    {
        $message = $response->json('message');
        $text = is_string($message) && $message !== '' ? mb_substr($message, 0, 300) : null;

        return match (true) {
            $response->status() === 401 => __('LinkedIn no aceptó el acceso. Vuelve a conectar LinkedIn en Conexiones.'),
            $response->status() === 403 => __('LinkedIn no dio permiso para esto. Revisa que tu usuario tenga un rol en la cuenta publicitaria y en la página, y que la app tenga aprobado el producto.').($text !== null ? ' ('.$text.')' : ''),
            $response->status() === 429 => __('LinkedIn pidió esperar: se pasó el límite de llamadas. Se reintenta solo.'),
            $text !== null => __('LinkedIn respondió: :msg', ['msg' => $text]),
            default => __('LinkedIn respondió :status.', ['status' => $response->status()]),
        };
    }

    /** ¿El error pide volver a conectar (token revocado o vencido)? */
    public static function needsReconnect(Response $response): bool
    {
        return $response->status() === 401;
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    private function send(OAuthConnection $connection, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): Response
    {
        return $this->call($this->tokens->accessToken($connection), $method, $path, $query, $body, $headers);
    }

    /**
     * Llamada con un token suelto (al conectar todavía no hay conexión guardada). Un 401 pide volver a conectar.
     *
     * @param  array<string, string|int>  $query
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    public function call(string $token, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): Response
    {
        $url = rtrim((string) config('igr-connections.linkedin.api_url'), '/').'/'.ltrim($path, '/');
        if ($query !== []) {
            $pairs = [];
            foreach ($query as $k => $v) {
                $pairs[] = $k.'='.$v;
            }
            $url .= (str_contains($url, '?') ? '&' : '?').implode('&', $pairs);
        }
        try {
            $request = Http::withToken($token)->acceptJson()->timeout(20)->withHeaders($headers + [
                'LinkedIn-Version' => self::VERSION,
                'X-Restli-Protocol-Version' => '2.0.0',
            ]);
            $response = match ($method) {
                'post' => $request->asJson()->post($url, $body ?? []),
                'delete' => $request->delete($url),
                default => $request->get($url),
            };
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con LinkedIn. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
        if (self::needsReconnect($response)) {
            throw ConnectionError::reconnect('LinkedIn');
        }

        return $response;
    }
}
