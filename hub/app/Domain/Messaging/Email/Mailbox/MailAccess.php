<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

/**
 * ¿Un correo trae con qué entrar a una cuenta? (0.96.0, docs/diseno/correo-que-entra.md §3): el código de una red social, el enlace para cambiar
 * una contraseña. Muchos negocios tienen sus cuentas a nombre de ventas@, y ese buzón antes lo leía una sola persona: en «Otros correos» solo lo
 * abre quien administra el negocio. Ante la duda, sí: quien no lo puede leer sabe a quién pedírselo.
 */
final class MailAccess
{
    /** Con el principio basta: lo dicen arriba, y un boletín puede traer cualquier palabra más abajo. */
    private const READ = 4000;

    private const KEY = '(?:c[oó]digos?|codes?|claves?|pin|otp|contrase[nñ]as?|passwords?|passcode|senhas?)';

    private const FOR = '(?:verificaci[oó]n|verificar|verification|verify|verifica[cç][aã]o|seguridad|security|seguran[cç]a|acceso|access|ingresar|ingreso|inici(?:o|ar) (?:de )?sesi[oó]n|log ?-?in|sign ?-?in|autenticaci[oó]n|authentication|confirmaci[oó]n|confirmation|confirmar|recuperaci[oó]n|recuperar|recovery|recover|restablec\w*|redefinir|reset|cambiar|change|temporal|temporary|provisional|un solo uso|one[- ]time)';

    public static function brings(string $subject, string $text): bool
    {
        $said = mb_substr($subject."\n".$text, 0, self::READ);

        return preg_match('/\b'.self::KEY.'\b[^.!?\n]{0,60}\b'.self::FOR.'\b|\b'.self::FOR.'\b[^.!?\n]{0,60}\b'.self::KEY.'\b/iu', $said) === 1
            // «482913 es tu código», «Tu código: 482 913»
            || preg_match('/\b\d{3}[ -]?\d{1,5}\b.{0,30}\b(?:es (?:tu|su|el)|is your|é o seu)\b|\b(?:tu|su|your|seu) '.self::KEY.'\b.{0,60}?\b\d{3}[ -]?\d{1,5}\b/isu', $said) === 1
            || preg_match('~https?://[^\s<>]*(?:reset|recover|recuperar|restablec|magic-?link)[^\s<>]*~i', $said) === 1;
    }

    /** El asunto para quien no lo puede abrir: sin los números, que pueden ser el código. */
    public static function covered(string $subject): string
    {
        return (string) preg_replace('/\d/', '•', $subject);
    }
}
