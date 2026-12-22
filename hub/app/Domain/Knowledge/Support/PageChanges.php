<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

/**
 * Qué cambió en una página que se volvió a leer sola (0.78.0), solo lo que le importa a un cliente: precios, plazos y
 * políticas (envíos, cambios, garantías, horarios, pagos). Sin IA: compara frase por frase y junta la de antes con la que
 * más se le parece ahora. Lo demás (un texto nuevo, una foto, una fecha) no se avisa.
 */
final class PageChanges
{
    public const MAX = 6;

    private const FIGURE = '/[$€]\s?\d|\d\s?%|\b\d[\d.,]*\s*(?:cop|mxn|usd|pesos|dolares|mil\b|millon|dias?\b|horas?\b|minutos?\b|semanas?\b|mes(?:es)?\b|anos?\b|a\.?\s?m\b|p\.?\s?m\b)/u';

    private const POLICY = '/\b(?:devoluci|reembols|garanti|cambios?\b|cancelaci|envios?\b|domicilio|entregas?\b|horarios?\b|atendemos|contraentrega|cuotas?\b|anticipo|abono|descuento|gratis\b)/u';

    /**
     * @param  list<string>  $before  los trozos como estaban, con su título (muchas páginas ponen ahí el precio)
     * @param  list<string>  $after  los trozos como quedaron
     * @return list<array{before: string|null, after: string|null}>
     */
    public static function between(array $before, array $after): array
    {
        $old = self::sentences($before);
        $new = self::sentences($after);
        $gone = array_filter(array_diff_key($old, $new), self::matters(...));
        $added = array_diff_key($new, $old);
        $out = [];
        foreach ($gone as $text) {
            $best = null;
            $score = 50.0;
            foreach ($added as $key => $candidate) {
                similar_text(mb_substr($text, 0, 300), mb_substr($candidate, 0, 300), $percent);
                if ($percent > $score) {
                    [$best, $score] = [$key, $percent];
                }
            }
            $out[] = ['before' => self::clip($text), 'after' => $best !== null ? self::clip($added[$best]) : null];
            if ($best !== null) {
                unset($added[$best]);
            }
            if (count($out) >= self::MAX) {
                return $out;
            }
        }
        foreach (array_filter($added, self::matters(...)) as $text) {
            if (count($out) >= self::MAX) {
                break;
            }
            $out[] = ['before' => null, 'after' => self::clip($text)];
        }

        return $out;
    }

    /**
     * @param  list<string>  $texts
     * @return array<string, string> la frase por su texto sin tildes ni mayúsculas
     */
    private static function sentences(array $texts): array
    {
        $out = [];
        foreach (preg_split('/\n+|(?<=[.!?])\s+(?=[\p{Lu}¿¡])/u', implode("\n", $texts)) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line !== '') {
                $out[KnowledgeText::normalize($line)] ??= $line;
            }
        }

        return $out;
    }

    private static function matters(string $text): bool
    {
        // «Publicado hace 3 días» cambia solo todas las semanas.
        $plain = (string) preg_replace('/\bhace\s+\d+\s+\w+/u', '', strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']));

        return preg_match(self::FIGURE, $plain) === 1 || preg_match(self::POLICY, $plain) === 1;
    }

    private static function clip(string $text): string
    {
        return mb_strimwidth($text, 0, 300, '…');
    }
}
