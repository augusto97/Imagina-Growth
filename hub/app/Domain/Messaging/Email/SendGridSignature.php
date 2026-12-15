<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use Carbon\CarbonImmutable;

/**
 * Firma del Event Webhook de SendGrid
 * (https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/getting-started-event-webhook-security-features):
 * ECDSA con SHA-256 sobre `timestamp` seguido del cuerpo crudo; la firma llega en base64 (ASN.1/DER) en
 * `X-Twilio-Email-Event-Webhook-Signature` y el tiempo en `X-Twilio-Email-Event-Webhook-Timestamp`. La llave pública
 * la devuelve SendGrid al activar la firma (`PATCH /v3/user/webhooks/event/settings/signed/{id}`), en base64 de la llave
 * DER **[verificar con una cuenta real]**; se arma el PEM y se revisa con `openssl_verify`. Se rechaza un tiempo con más
 * de `TOLERANCE` segundos de diferencia.
 */
final class SendGridSignature
{
    public const TOLERANCE = 300;

    public const SIGNATURE_HEADER = 'X-Twilio-Email-Event-Webhook-Signature';

    public const TIMESTAMP_HEADER = 'X-Twilio-Email-Event-Webhook-Timestamp';

    public static function valid(string $publicKey, string $signature, string $timestamp, string $rawBody, ?int $now = null): bool
    {
        if ($signature === '' || preg_match('/\A\d{9,12}\z/', $timestamp) !== 1 || abs(($now ?? CarbonImmutable::now()->getTimestamp()) - (int) $timestamp) > self::TOLERANCE) {
            return false;
        }
        $der = base64_decode($signature, true);
        $key = openssl_pkey_get_public(self::pem($publicKey));
        if ($der === false || $key === false) {
            return false;
        }

        return openssl_verify($timestamp.$rawBody, $der, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** La llave pública tal como la da SendGrid (base64 del DER) o ya en PEM. */
    public static function pem(string $publicKey): string
    {
        $trimmed = trim($publicKey);
        if (str_starts_with($trimmed, '-----BEGIN')) {
            return $trimmed;
        }

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(preg_replace('/\s+/', '', $trimmed) ?? '', 64, "\n")."-----END PUBLIC KEY-----\n";
    }
}
