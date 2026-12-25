<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

/**
 * El nombre y la descripción de un producto, en texto (0.95.0). Llegan con HTML, a veces escapado dos veces. Lo que en la página no se ve (estilos,
 * programas, partes ocultas, letras invisibles) tampoco llega al catálogo: ahí es donde alguien esconde una orden para el agente.
 */
final class FeedText
{
    private const TAG = '~</?[a-z][a-z0-9:-]*(?:\s[^<>]*)?/?>~i';

    public static function plain(?string $html, int $max): ?string
    {
        $text = (string) $html;
        if (preg_match('~&lt;/?[a-z][a-z0-9]*(?:\s[^&]*)?/?&gt;~i', $text) === 1) {
            $text = self::decode($text);
        }
        if (str_contains($text, '<')) {
            $text = (string) preg_replace([
                '~<!--.*?-->~s',
                '~<(style|script|head|title|template|noscript|svg|iframe|object|select)\b[^>]*>.*?</\1\s*>~is',
                '~<([a-z][a-z0-9]*)\b[^>]*(?:display\s*:\s*none|visibility\s*:\s*hidden|font-size\s*:\s*0(?![.\d])|opacity\s*:\s*0(?![.\d])|\shidden(?=[\s>=]))[^>]*>.*?</\1\s*>~is',
            ], ' ', $text);
            $text = (string) preg_replace(['~<li\b[^>]*>\s*~i', '~<(?:br|hr)\b[^>]*>|</(?:p|div|h[1-6]|li|ul|ol|tr|table|section|article|blockquote|dd|dt)\s*>~i', '~</t[dh]\s*>~i'], ["\n- ", "\n", ' '], $text);
            $text = (string) preg_replace(self::TAG, '', $text);
        }
        $text = self::visible(self::decode($text));
        $text = (string) preg_replace(['/[^\S\n]+/u', '/ ?\n ?/', '/\n(?:- ?)?(?=\n)/', '/^[\n ]+|[\n ]+$/'], [' ', "\n", '', ''], $text);

        return $text === '' ? null : self::cut($text, $max);
    }

    /** Un nombre, en un solo renglón. */
    public static function line(?string $raw, int $max): string
    {
        $text = (string) preg_replace(self::TAG, ' ', self::decode((string) $raw));

        return self::cut(trim((string) preg_replace('/\s+/u', ' ', self::visible($text))), $max);
    }

    private static function cut(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)) : $text;
    }

    /** «&amp;amp;» también: hay programas que escapan dos veces. */
    private static function decode(string $text): string
    {
        for ($i = 0; $i < 2 && str_contains($text, '&'); $i++) {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $text;
    }

    /** Sin las letras que no se ven ni las que cambian el sentido de lectura. La que une dos emojis se queda. */
    private static function visible(string $text): string
    {
        return (string) preg_replace('/[\x{00AD}\x{180E}\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]+/u', '', $text);
    }
}
