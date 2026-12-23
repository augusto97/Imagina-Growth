<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * Un texto que no cabe en un mensaje del canal, en partes que sí caben (0.84.0): se corta donde lo cortaría una persona (un
 * párrafo, un renglón, una frase, una palabra), sin partir un enlace ni una letra. Todas juntas dicen lo mismo.
 */
final class LongText
{
    /** De mejor a peor sitio para cortar. El corte de una frase va después de su punto. */
    private const PLACES = ['/\n\s*\n/u', '/\n/u', '/[.!?…](?=\s)/u', '/\s/u'];

    /**
     * @param  bool  $bytes  `$max` cuenta bytes y no letras (Instagram)
     * @return non-empty-list<string>
     */
    public static function parts(string $text, int $max, bool $bytes = false): array
    {
        $rest = trim($text);
        $parts = [];
        while (($bytes ? strlen($rest) : mb_strlen($rest)) > $max) {
            $head = $bytes ? mb_strcut($rest, 0, $max, 'UTF-8') : mb_substr($rest, 0, $max);
            $cut = self::cut($head, mb_substr(substr($rest, strlen($head), 8), 0, 1));
            $parts[] = rtrim(substr($rest, 0, $cut));
            $rest = ltrim(substr($rest, $cut));
        }

        return [...$parts, $rest];
    }

    /** Dónde cortar, en bytes: el mejor sitio de la segunda mitad, para no dejar un primer mensaje muy corto. */
    private static function cut(string $head, string $next): int
    {
        $space = 0;
        foreach (self::PLACES as $place) {
            if ((int) preg_match_all($place, $head.$next, $found, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            [$match, $at] = $found[0][count($found[0]) - 1];
            $at = trim($match) !== '' ? $at + strlen($match) : $at;
            if ($at * 2 >= strlen($head)) {
                return $at;
            }
            $space = max($space, $at);
        }

        return $space > 0 ? $space : strlen($head);
    }
}
