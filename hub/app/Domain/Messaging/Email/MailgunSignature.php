<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use Carbon\CarbonImmutable;

/**
 * Firma de los webhooks de Mailgun (https://documentation.mailgun.com/docs/mailgun/user-manual/webhooks/securing-webhooks):
 * `signature {timestamp, token, signature}` en el cuerpo, con `signature` = HMAC-SHA256 en hexadecimal de
 * `timestamp . token` (sin separador) con la «HTTP webhook signing key» de la cuenta (no la clave de API).
 *
 * Mailgun pide no ser estricto con la hora («There can be delays in webhook processing that are outside of Mailgun's
 * control, so don't be too aggressive with this check») y no reintenta el aviso de entregado: se acepta un `timestamp`
 * de hasta `TOLERANCE` segundos atrás (un día, más que sus reintentos de 5 min a 4 h) y de hasta `FUTURE` adelante (reloj
 * corrido). Lo que impide repetir un aviso es el `token` de un solo uso (`WebhookReplay`, guardado `replayTtl()`).
 */
final class MailgunSignature
{
    /** Segundos hacia atrás que se acepta la hora de la firma. */
    public const TOLERANCE = 86400;

    /** Segundos hacia adelante (un reloj corrido). */
    public const FUTURE = 300;

    public static function valid(string $signingKey, mixed $timestamp, mixed $token, mixed $signature, ?int $now = null): bool
    {
        if (! is_scalar($timestamp) || ! is_string($token) || ! is_string($signature) || $token === '' || preg_match('/\A\d{9,12}\z/', (string) $timestamp) !== 1) {
            return false;
        }
        $age = ($now ?? CarbonImmutable::now()->getTimestamp()) - (int) $timestamp;
        if ($age > self::TOLERANCE || -$age > self::FUTURE) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', (string) $timestamp.$token, $signingKey), strtolower($signature));
    }

    /** Cuánto se recuerda un `token`: lo que dura válida su firma. */
    public static function replayTtl(): int
    {
        return self::TOLERANCE + self::FUTURE;
    }

    /**
     * Lo que mandaría Mailgun (para las pruebas).
     *
     * @return array{timestamp: string, token: string, signature: string}
     */
    public static function sign(string $signingKey, string $token, ?int $at = null): array
    {
        $timestamp = (string) ($at ?? CarbonImmutable::now()->getTimestamp());

        return ['timestamp' => $timestamp, 'token' => $token, 'signature' => hash_hmac('sha256', $timestamp.$token, $signingKey)];
    }
}
