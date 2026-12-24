<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use Illuminate\Support\Str;

/**
 * La idea que escribe el negocio en «Si el cliente dice…» (0.93.0): «pide que le devuelvan el dinero». Cómo se limpia, su huella (la misma
 * idea en dos lugares es una) y por qué no sirve, en palabras.
 */
final class Phrase
{
    public const MAX = 120;

    private const MIN_WORDS = 2;

    private const MIN_LETTERS = 6;

    /** En una línea, sin comillas alrededor ni punto final. */
    public static function clean(mixed $text): string
    {
        $text = is_string($text) ? trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8'))) : '';

        return trim($text, " \t\n\r\0\x0B\"'«»“”.…");
    }

    /** Sin tildes, mayúsculas ni signos. */
    public static function fold(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
    }

    public static function key(string $phrase): string
    {
        return substr(sha1(self::fold($phrase)), 0, 16);
    }

    /** Por qué no se puede usar, dicho para quien la escribe; null si sirve. */
    public static function problem(string $phrase): ?string
    {
        $fold = self::fold($phrase);
        if ($fold === '') {
            return __('Escribe qué tendría que decir el cliente, como «pregunta por ventas al por mayor».');
        }
        if (mb_strlen($phrase) > self::MAX) {
            return __('Escríbelo más corto: caben :max letras.', ['max' => self::MAX]);
        }
        if (count(explode(' ', $fold)) < self::MIN_WORDS || strlen(str_replace(' ', '', $fold)) < self::MIN_LETTERS) {
            return __('Escribe una idea completa, como «pide que le devuelvan el dinero». Una palabra suelta no alcanza.');
        }
        $topic = SensitiveIdea::of($phrase);

        return $topic === null ? null : SensitiveIdea::message($topic);
    }
}
