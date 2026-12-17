<?php

declare(strict_types=1);

namespace App\Support\Net;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Los topes de lo público (0.67.0, auditoría B5, B19 y B21): varios contadores a la vez (red, sitio, visitante,
 * destino…) que se miran juntos y se cuentan solo si ninguno se pasó. Las claves que vienen de afuera (un
 * `anonymous_id`, un correo, un token de la URL) se acotan y se pasan por hash: nunca van en claro ni sin tope de largo.
 * La red siempre es `ClientIp::key()` (IPv6 por su /64, en HMAC).
 */
final class PublicLimit
{
    /**
     * ¿Se pasó alguno? Devuelve los segundos que faltan (para `Retry-After`) o null si pasó y quedó contado en todos.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $limits  [clave, máximo, segundos]; un máximo ≤ 0 no cuenta
     */
    public static function attempt(array $limits): ?int
    {
        $limits = array_values(array_filter($limits, fn (array $l): bool => $l[1] > 0));
        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }
        foreach ($limits as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        return null;
    }

    /** Solo mirar, sin contar: los segundos que faltan o null. */
    public static function blocked(string $key, int $max): ?int
    {
        return $max > 0 && RateLimiter::tooManyAttempts($key, $max) ? max(1, RateLimiter::availableIn($key)) : null;
    }

    /** La clave de la red de la petición para un tope (`pub:{bucket}:ip:…`). */
    public static function network(string $bucket, Request|string|null $request): string
    {
        return 'pub:'.$bucket.':'.ClientIp::key($request);
    }

    /** Una clave elegida desde afuera (aid, token, correo): acotada y con hash (B21). */
    public static function hashed(string $bucket, string $value): string
    {
        return 'pub:'.$bucket.':h:'.substr(hash('sha256', mb_substr($value, 0, 256)), 0, 32);
    }

    /** El mensaje de un 429, en español neutro. */
    public static function message(): string
    {
        return __('Demasiados intentos. Espera un momento e inténtalo de nuevo.');
    }

    /**
     * La respuesta 429 de JSON con `Retry-After` y el mensaje.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function response(int $retryAfter, array $body = [], array $headers = []): JsonResponse
    {
        return response()->json($body + ['error' => 'rate_limited', 'message' => self::message()], 429)
            ->withHeaders($headers + ['Retry-After' => (string) max(1, $retryAfter)]);
    }
}
