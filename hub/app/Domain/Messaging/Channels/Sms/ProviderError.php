<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Sms;

use App\Support\Pii\Pii;

/**
 * El código y el motivo de un error de Infobip o BulkGate como se guardan en el mensaje (0.58.0): el código cabe en
 * `messages.error_code` y el motivo va sin teléfonos ni correos (`Pii::scrub`), porque el proveedor a veces repite el
 * número del destino y el motivo viaja en el evento `message.failed`.
 */
final class ProviderError
{
    /** El largo de `messages.error_code`. */
    public const CODE_MAX = 40;

    public const MESSAGE_MAX = 300;

    public static function code(mixed $code, int|string $fallback): string
    {
        $value = is_scalar($code) && trim((string) $code) !== '' ? trim((string) $code) : (string) $fallback;

        return mb_substr($value, 0, self::CODE_MAX);
    }

    public static function message(mixed $message): ?string
    {
        if (! is_string($message) || trim($message) === '') {
            return null;
        }

        return mb_substr(Pii::scrub(trim($message)), 0, self::MESSAGE_MAX);
    }
}
