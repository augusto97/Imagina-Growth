<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use Carbon\CarbonImmutable;

/**
 * Firma de los webhooks de Resend, al estilo Svix (https://resend.com/docs/webhooks/verify-webhooks-requests y
 * https://docs.svix.com/receiving/verifying-payloads/how-manual): cabeceras `svix-id`, `svix-timestamp` y
 * `svix-signature` (o con el prefijo `webhook-`); se firma `id.timestamp.cuerpo crudo` con HMAC-SHA256 y la llave es el
 * secreto `whsec_…` sin el prefijo y decodificado de base64. La cabecera trae una o más firmas `v1,<base64>` separadas
 * por espacios. Se rechaza un `timestamp` con más de `TOLERANCE` segundos de diferencia.
 */
final class SvixSignature
{
    public const TOLERANCE = 300;

    /** Los secretos de Svix traen 24 bytes; menos de 16 no es un secreto copiado entero. */
    private const MIN_KEY_BYTES = 16;

    private const SECRET_PREFIX = 'whsec_';

    public static function valid(string $secret, string $id, string $timestamp, string $header, string $rawBody, ?int $now = null): bool
    {
        if ($id === '' || preg_match('/\A\d{9,12}\z/', $timestamp) !== 1 || abs(($now ?? CarbonImmutable::now()->getTimestamp()) - (int) $timestamp) > self::TOLERANCE) {
            return false;
        }
        $key = self::key($secret);
        if ($key === null) {
            return false;
        }
        $expected = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$rawBody, $key, true));
        foreach (preg_split('/\s+/', trim($header)) ?: [] as $entry) {
            [$version, $signature] = array_pad(explode(',', $entry, 2), 2, '');
            if ($version === 'v1' && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /** ¿Tiene la forma de un secreto de firma (`whsec_` y al menos `MIN_KEY_BYTES` bytes en base64)? */
    public static function looksValid(string $secret): bool
    {
        $key = str_starts_with($secret, self::SECRET_PREFIX) ? self::key($secret) : null;

        return $key !== null && strlen($key) >= self::MIN_KEY_BYTES;
    }

    /** La cabecera `svix-signature` que mandaría Resend (para las pruebas). */
    public static function sign(string $secret, string $id, string $timestamp, string $rawBody): string
    {
        return 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$rawBody, (string) self::key($secret), true));
    }

    private static function key(string $secret): ?string
    {
        $encoded = str_starts_with($secret, self::SECRET_PREFIX) ? substr($secret, strlen(self::SECRET_PREFIX)) : $secret;
        $key = base64_decode($encoded, true);

        return $key !== false && $key !== '' ? $key : null;
    }
}
