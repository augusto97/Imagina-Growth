<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Sms;

use App\Support\Phone\Phone;

/**
 * El remitente de un SMS (0.58.0): un número (se guarda en E.164), un código corto (solo dígitos, sin «+») o un nombre
 * alfanumérico. Infobip acepta los tres en `sender` (https://www.infobip.com/docs/api/channels/sms/outbound-sms/send-message/send-sms-messages);
 * el nombre alfanumérico tiene hasta 11 caracteres (el límite de GSM; el país puede exigir registrarlo).
 */
final class SmsSender
{
    public const ALPHA_MIN = 3;

    public const ALPHA_MAX = 11;

    /** Un código corto: de 3 a 8 dígitos sin «+» (los números de teléfono tienen más). */
    public const SHORT_CODE_MIN = 3;

    public const SHORT_CODE_MAX = 8;

    /**
     * @return array{value: string, kind: 'phone'|'short_code'|'alphanumeric'}|null
     */
    public static function parse(string $raw, string $country): ?array
    {
        $value = trim($raw);
        if (preg_match('/^\+?[\d\s().-]+$/', $value) === 1) {
            $digits = (string) preg_replace('/\D/', '', $value);
            if (! str_starts_with($value, '+') && strlen($digits) >= self::SHORT_CODE_MIN && strlen($digits) <= self::SHORT_CODE_MAX) {
                return ['value' => $digits, 'kind' => 'short_code'];
            }
            $phone = self::phone($value, $country);

            return $phone !== null ? ['value' => $phone, 'kind' => 'phone'] : null;
        }
        if (self::alphanumeric($value)) {
            return ['value' => $value, 'kind' => 'alphanumeric'];
        }

        return null;
    }

    /** Un número en E.164: con el país del negocio o, si viene con el indicativo sin «+», con él. */
    public static function phone(string $raw, string $country): ?string
    {
        $phone = Phone::toE164($raw, $country);
        if ($phone === null && ! str_starts_with(trim($raw), '+')) {
            $phone = Phone::toE164('+'.preg_replace('/\D/', '', $raw), $country);
        }

        return $phone;
    }

    /** De 3 a 11 letras y números, con al menos una letra. */
    public static function alphanumeric(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9]{'.self::ALPHA_MIN.','.self::ALPHA_MAX.'}$/', $value) === 1 && preg_match('/[A-Za-z]/', $value) === 1;
    }

    /** Lo que va al proveedor: el número sin «+» (Infobip y BulkGate lo piden con el indicativo, sin el signo). */
    public static function forApi(string $sender): string
    {
        return preg_match('/^\+\d+$/', $sender) === 1 ? substr($sender, 1) : $sender;
    }

    /** El número de un entrante o de un destino en E.164: los proveedores lo mandan con el indicativo y sin «+». */
    public static function international(string $raw): string
    {
        $digits = (string) preg_replace('/\D/', '', $raw);

        return $digits !== '' && ! str_starts_with(trim($raw), '+') ? '+'.$digits : trim($raw);
    }
}
