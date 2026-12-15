<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use Carbon\CarbonImmutable;

/**
 * Firma de los webhooks de Mailgun (https://documentation.mailgun.com/docs/mailgun/user-manual/webhooks/securing-webhooks):
 * `signature {timestamp, token, signature}` en el cuerpo, con `signature` = HMAC-SHA256 en hexadecimal de
 * `timestamp . token` (sin separador) con la «HTTP webhook signing key» de la cuenta (no la clave de API). Se rechaza un
 * `timestamp` con más de `TOLERANCE` segundos (la spec pide 5 minutos; Mailgun pide no ser muy estricto: **[verificar]**
 * que cada reintento llegue con un `timestamp` nuevo) y un `token` repetido (`WebhookReplay`).
 */
final class MailgunSignature
{
    public const TOLERANCE = 300;

    public static function valid(string $signingKey, mixed $timestamp, mixed $token, mixed $signature, ?int $now = null): bool
    {
        if (! is_scalar($timestamp) || ! is_string($token) || ! is_string($signature) || $token === '' || preg_match('/\A\d{9,12}\z/', (string) $timestamp) !== 1) {
            return false;
        }
        if (abs(($now ?? CarbonImmutable::now()->getTimestamp()) - (int) $timestamp) > self::TOLERANCE) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', (string) $timestamp.$token, $signingKey), strtolower($signature));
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
