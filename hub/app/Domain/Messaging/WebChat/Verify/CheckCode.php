<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Models\WebChatCheck;

/**
 * El código de seis números. Solo se guarda su huella, atada a la fila que lo pidió: el mismo número en otro chat no sirve.
 */
final class CheckCode
{
    public static function make(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public static function hash(string $checkId, string $code): string
    {
        return hash_hmac('sha256', 'web-chat-check:'.$checkId.':'.$code, (string) config('app.key'));
    }

    /** ¿Es el código de esa fila? En tiempo constante, también cuando la fila todavía no tiene uno. */
    public static function matches(WebChatCheck $check, string $code): bool
    {
        return hash_equals($check->code_hash ?? str_repeat('0', 64), self::hash($check->id, $code)) && $check->code_hash !== null;
    }

    /** Lo que escribió o pegó en la casilla: «482913», «482 913» o «482-913». */
    public static function clean(mixed $typed): ?string
    {
        $digits = is_scalar($typed) ? (string) preg_replace('/[\s.\-–—]+/u', '', (string) $typed) : '';

        return preg_match('/^\d{6}$/', $digits) === 1 ? $digits : null;
    }
}
