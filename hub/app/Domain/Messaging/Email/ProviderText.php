<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Support\Pii\Pii;

/**
 * Lo que dice un proveedor (un error, el motivo de un rebote) antes de guardarlo o mostrarlo: los correos que traiga van
 * enmascarados con `Pii::mask` (el motivo de un fallo va al evento `message.failed`) y se corta a `MAX` caracteres.
 */
final class ProviderText
{
    public const MAX = 300;

    /** Largo de `messages.error_code` y del `error_code` de `message.failed`. */
    public const CODE_MAX = 40;

    public static function clean(mixed $text): ?string
    {
        if (! is_string($text) || trim($text) === '') {
            return null;
        }
        $masked = (string) preg_replace_callback('/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+\.[A-Za-z]{2,}/u', fn (array $m) => (string) Pii::mask($m[0]), trim($text));

        return mb_substr($masked, 0, self::MAX);
    }

    /** Un código del proveedor para `error_code`. */
    public static function code(mixed $code): ?string
    {
        if (! is_scalar($code) || trim((string) $code) === '') {
            return null;
        }

        return mb_substr(trim((string) $code), 0, self::CODE_MAX);
    }

    /** El ID de un mensaje sin los `<>` (Brevo y Mailgun los ponen en la respuesta y no siempre en los avisos). */
    public static function messageId(mixed $id): ?string
    {
        if (! is_scalar($id)) {
            return null;
        }
        $clean = trim(trim((string) $id), '<>');

        return $clean !== '' ? mb_substr($clean, 0, 190) : null;
    }
}
