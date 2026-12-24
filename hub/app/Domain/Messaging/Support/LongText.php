<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * Un texto que no cabe en un mensaje del canal, en partes que sí caben (0.84.0): se corta donde lo cortaría una persona (un
 * párrafo, un renglón, una frase, una palabra), sin partir un enlace ni una letra. Todas juntas dicen lo mismo.
 *
 * El editor del chat dice antes en cuántos mensajes saldrá (0.85.0) con la misma cuenta (`features/inbox/textParts.ts`): lo que
 * cambie aquí cambia allá, y los casos de los dos están en `tests/fixtures/inbox/long-text.json`.
 */
final class LongText
{
    /** De mejor a peor sitio para cortar: el espacio donde termina un párrafo, un renglón, una frase o una palabra. */
    private const PLACES = ['/\n\s*\n/u', '/\n/u', '/(?<=[.!?…])\s/u', '/\s/u'];

    /**
     * @param  bool  $bytes  `$max` cuenta bytes y no letras (Instagram)
     * @param  int  $limit  cuántas partes como mucho: si hay más texto, queda entero en una última que ya no cabe
     * @return non-empty-list<string>
     */
    public static function parts(string $text, int $max, bool $bytes = false, int $limit = PHP_INT_MAX): array
    {
        $rest = self::trim($text);
        $parts = [];
        while (count($parts) < $limit && ($bytes ? strlen($rest) : mb_strlen($rest)) > $max) {
            $head = $bytes ? mb_strcut($rest, 0, $max, 'UTF-8') : mb_substr($rest, 0, $max);
            $cut = self::cut($head, mb_substr(substr($rest, strlen($head), 8), 0, 1));
            $parts[] = self::trim(substr($rest, 0, $cut));
            $rest = self::trim(substr($rest, $cut));
        }

        return [...$parts, $rest];
    }

    /**
     * Lo que sigue en el texto después de esas partes, como se escribió (0.85.0).
     *
     * @param  list<string>  $parts  las primeras, en orden
     */
    public static function after(string $text, array $parts): string
    {
        foreach ($parts as $part) {
            $text = substr($text, (int) strpos($text, $part) + strlen($part));
        }

        return self::trim($text);
    }

    /** Dónde cortar, en bytes: el mejor sitio de la segunda mitad, para no dejar un primer mensaje muy corto. */
    private static function cut(string $head, string $next): int
    {
        $space = 0;
        foreach (self::PLACES as $place) {
            if ((int) preg_match_all($place, $head.$next, $found, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            $at = $found[0][count($found[0]) - 1][1];
            if ($at * 2 >= strlen($head)) {
                return $at;
            }
            $space = max($space, $at);
        }

        return $space > 0 ? $space : strlen($head);
    }

    /** Sin los espacios de los bordes, también los que no se cortan (un texto pegado de Word o de una página). */
    private static function trim(string $text): string
    {
        return preg_replace('/^\s+|(?<!\s)\s+$/u', '', $text) ?? trim($text);
    }
}
