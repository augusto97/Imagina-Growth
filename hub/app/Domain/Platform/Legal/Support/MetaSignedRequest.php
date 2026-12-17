<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Support;

/**
 * El `signed_request` que Meta manda a la devolución de llamada de borrado de datos de la app
 * (https://developers.facebook.com/docs/development/create-an-app/app-dashboard/data-deletion-callback): dos partes en
 * base64 URL separadas por un punto, la firma HMAC-SHA256 de la segunda con el secreto de la app y el JSON con
 * `algorithm`, `issued_at` y `user_id` (el identificador de la persona en esta app).
 *
 * Vence (0.67.0, auditoría C13): sin `issued_at`, con la hora más de 5 minutos en el futuro o de hace más de 24 horas no
 * sirve. Antes, uno capturado se podía repetir meses después y desconectaba las conexiones que la persona volvió a hacer.
 */
final class MetaSignedRequest
{
    /** Cuánto dura un `signed_request` (Meta llama enseguida; un día cubre sus reintentos). */
    public const MAX_AGE_SECONDS = 86400;

    private const FUTURE_SKEW_SECONDS = 300;

    /** El identificador de la persona, o null si la firma, el algoritmo o el contenido no sirven. */
    public static function userId(string $signedRequest, string $secret): ?string
    {
        if ($secret === '' || strlen($signedRequest) > 4096 || substr_count($signedRequest, '.') !== 1) {
            return null;
        }
        [$encodedSig, $encodedPayload] = explode('.', $signedRequest, 2);
        $signature = self::decode($encodedSig);
        $json = self::decode($encodedPayload);
        if ($signature === null || $json === null) {
            return null;
        }
        if (! hash_equals(hash_hmac('sha256', $encodedPayload, $secret, true), $signature)) {
            return null;
        }
        $payload = json_decode($json, true);
        if (! is_array($payload) || strtoupper((string) ($payload['algorithm'] ?? '')) !== 'HMAC-SHA256') {
            return null;
        }
        $issuedAt = $payload['issued_at'] ?? null;
        if (is_string($issuedAt) && ctype_digit($issuedAt)) {
            $issuedAt = (int) $issuedAt;
        }
        $now = now()->getTimestamp();
        if (! is_int($issuedAt) || $issuedAt > $now + self::FUTURE_SKEW_SECONDS || $issuedAt < $now - self::MAX_AGE_SECONDS) {
            return null;
        }
        $userId = $payload['user_id'] ?? null;
        if (is_int($userId)) {
            $userId = (string) $userId;
        }

        return is_string($userId) && preg_match('/^\d{1,32}$/', $userId) === 1 ? $userId : null;
    }

    /** Arma uno firmado (lo usan las pruebas y la herramienta de prueba de la guía). */
    public static function make(string $userId, string $secret, ?int $issuedAt = null): string
    {
        $payload = self::encode((string) json_encode(['algorithm' => 'HMAC-SHA256', 'issued_at' => $issuedAt ?? now()->getTimestamp(), 'user_id' => $userId]));

        return self::encode(hash_hmac('sha256', $payload, $secret, true)).'.'.$payload;
    }

    private static function decode(string $part): ?string
    {
        if ($part === '' || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $part) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($part, '-_', '+/'), true);

        return $raw === false ? null : $raw;
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
