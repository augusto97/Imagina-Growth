<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Rechaza contraseñas fáciles de adivinar (0.67.0, auditoría de seguridad A10), sin llamar a ningún servicio de terceros:
 *
 * - pocas letras distintas o un patrón que se repite (`aaaaaaaaaa`, `1212121212`, `abcabcabcabc`);
 * - una secuencia o una fila del teclado (`1234567890`, `abcdefghij`, `qwertyuiop`, `1q2w3e4r5t`);
 * - una palabra común de `resources/security/common-passwords.txt` con números o símbolos alrededor (`Colombia2026!`,
 *   `p4ssw0rd123`, `Te-amo-1234`);
 * - el correo o el nombre de la persona (`$personal`), o la marca de la plataforma.
 *
 * `Password::defaults()` la lleva sin datos de la persona; el registro, cambiar y restablecer la contraseña la llevan con
 * su correo y su nombre (`PasswordValidationRules`).
 */
final class NotCommonPassword implements ValidationRule
{
    private const SEQUENCES = [
        '01234567890', 'abcdefghijklmnopqrstuvwxyz', 'qwertyuiopasdfghjklzxcvbnm', 'qwertyuiop', 'asdfghjklñ', 'zxcvbnm',
        '1qaz2wsx3edc4rfv5tgb6yhn', 'qazwsxedcrfvtgbyhnujmikolp', '1q2w3e4r5t6y7u8i9o0p', 'q1w2e3r4t5y6u7i8o9p0',
        'a1b2c3d4e5f6g7h8i9', '1a2b3c4d5e6f7g8h9i',
    ];

    /** @var array<string, true>|null */
    private static ?array $list = null;

    /** @param  list<string|null>  $personal  correo, nombre… de la persona */
    public function __construct(private readonly array $personal = []) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && self::isWeak($value, $this->personal)) {
            $fail(__('Esa contraseña es muy fácil de adivinar. Usa una frase que solo tú conozcas, por ejemplo tres palabras y un número.'));
        }
    }

    /** @param  list<string|null>  $personal */
    public static function isWeak(string $password, array $personal = []): bool
    {
        $plain = Str::transliterate(mb_strtolower(trim($password)));
        $alnum = (string) preg_replace('/[^a-z0-9]/', '', $plain);
        if ($plain === '' || count(array_unique(str_split($plain))) < 4 || self::repeats($plain) || self::repeats($alnum)) {
            return true;
        }
        if (strlen($alnum) >= 6 && self::inSequence($alnum)) {
            return true;
        }
        $list = self::list();
        // La palabra sin los números y símbolos de los extremos, también con los números que imitan letras (p4ssw0rd).
        $core = (string) preg_replace('/^[^a-z]+|[^a-z]+$/', '', $plain);
        $letters = (string) preg_replace('/[^a-z]/', '', $core);
        $unleet = (string) preg_replace('/[^a-z]/', '', strtr($core, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's']));
        foreach ([$alnum, $letters, $unleet] as $candidate) {
            if ($candidate !== '' && isset($list[$candidate])) {
                return true;
            }
        }

        return $letters !== '' && in_array($letters, self::personalWords($personal), true);
    }

    /** @return array<string, true> */
    private static function list(): array
    {
        if (self::$list === null) {
            $lines = @file(resource_path('security/common-passwords.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $words = array_filter(array_map('trim', $lines), fn (string $l): bool => $l !== '' && ! str_starts_with($l, '#'));
            self::$list = array_fill_keys($words, true);
        }

        return self::$list;
    }

    /** ¿Es la misma cadena repetida (`1212121212`, `abcabcabc`)? */
    private static function repeats(string $value): bool
    {
        $length = strlen($value);
        for ($size = 1; $size <= intdiv($length, 2); $size++) {
            if (substr(str_repeat(substr($value, 0, $size), intdiv($length, $size) + 1), 0, $length) === $value) {
                return true;
            }
        }

        return false;
    }

    private static function inSequence(string $value): bool
    {
        foreach (self::SEQUENCES as $sequence) {
            if (str_contains($sequence, $value) || str_contains(strrev($sequence), $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo que se adivina de la persona: el correo antes de la @ (entero y por partes) y cada palabra del nombre, de 4 letras
     * o más.
     *
     * @param  list<string|null>  $personal
     * @return list<string>
     */
    private static function personalWords(array $personal): array
    {
        $words = [];
        foreach ($personal as $value) {
            $value = Str::transliterate(mb_strtolower(trim((string) $value)));
            $local = str_contains($value, '@') ? strstr($value, '@', true) : $value;
            $words[] = (string) preg_replace('/[^a-z]/', '', (string) $local);
            foreach (preg_split('/[^a-z]+/', (string) $local) ?: [] as $part) {
                $words[] = $part;
            }
        }

        return array_values(array_unique(array_filter($words, fn (string $w): bool => strlen($w) >= 4)));
    }
}
