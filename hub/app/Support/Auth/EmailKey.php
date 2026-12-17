<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Illuminate\Support\Str;
use Normalizer;

/**
 * **La** forma de un correo para los límites de tasa del ingreso (0.67.0, auditoría de seguridad A9).
 *
 * La base compara los correos con `utf8mb4_unicode_ci`: ahí `ana@x.co`, `ána@x.co`, `ＡＮＡ@x.co` y `a{U+200B}na@x.co` son
 * el mismo correo (comprobado en MariaDB 11). Si el límite usara el texto tal cual, cada variante sería otra clave y el
 * tope por cuenta no frenaría nada. `normalize()` las lleva a la misma: compatibilidad Unicode (NFKD), sin marcas
 * combinantes (tildes), sin caracteres invisibles ni de control, en minúsculas y en ASCII.
 *
 * `hasHidden()` dice si un correo escrito trae caracteres que no se ven: el ingreso, el registro y el cambio de correo
 * los rechazan.
 */
final class EmailKey
{
    /** Formato, control, marcas combinantes o de cierre y separadores (espacios de todo tipo). */
    private const HIDDEN = '/[\p{Cf}\p{Cc}\p{Mn}\p{Me}\p{Z}]/u';

    public static function normalize(string $email): string
    {
        $value = trim(mb_substr($email, 0, 320));
        if (class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($value, Normalizer::FORM_KD);
            $value = is_string($decomposed) ? $decomposed : $value;
        }
        $value = (string) preg_replace(self::HIDDEN, '', $value);

        return Str::transliterate(mb_strtolower($value));
    }

    /** La clave de un correo para un límite: hash del correo normalizado, nunca el correo en claro. */
    public static function key(mixed $email): string
    {
        return hash('sha256', self::normalize(is_string($email) ? $email : ''));
    }

    public static function hasHidden(string $email): bool
    {
        return preg_match(self::HIDDEN, trim($email)) === 1;
    }
}
