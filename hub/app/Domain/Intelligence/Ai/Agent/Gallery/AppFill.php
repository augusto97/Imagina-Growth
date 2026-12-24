<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

/**
 * Llena las marcas `[[x]]` de una acción de la lista con lo que eligió la persona al configurarla (0.90.0). Las `{{x}}`, que son de cada chat,
 * quedan como están: las llena `ActionTemplate` al hacerla.
 */
final class AppFill
{
    private const MARK = '/\[\[([a-z_]+)\]\]/';

    private const LIVE = '/(\{\{[^{}]+\}\})/u';

    /** @return list<string> */
    public static function marks(string $text): array
    {
        preg_match_all(self::MARK, $text, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Una dirección: la que se pegó entera va tal cual; en las demás, cada parte va codificada.
     *
     * @param  array<string, mixed>  $marks
     * @param  array<string, string>  $query
     */
    public static function url(string $url, array $marks, array $query = []): string
    {
        $url = preg_match('/^\[\[([a-z_]+)\]\]$/', $url, $m) === 1 ? self::plain($marks[$m[1]] ?? '')
            : (string) preg_replace_callback(self::MARK, fn (array $m): string => rawurlencode(self::plain($marks[$m[1]] ?? '')), $url);
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode($name).'='.self::encoded(self::text($value, $marks));
        }

        return $pairs === [] ? $url : $url.(str_contains($url, '?') ? '&' : '?').implode('&', $pairs);
    }

    /** @param  array<string, mixed>  $marks */
    public static function text(string $text, array $marks): string
    {
        return (string) preg_replace_callback(self::MARK, fn (array $m): string => self::plain($marks[$m[1]] ?? ''), $text);
    }

    /**
     * Lo que lleva el cuerpo: donde solo está la marca va el valor entero, que puede ser otro grupo (`[[columnas]]`).
     *
     * @param  array<string, mixed>  $marks
     */
    public static function tree(mixed $tree, array $marks): mixed
    {
        if (is_string($tree)) {
            return preg_match('/^\[\[([a-z_]+)\]\]$/', $tree, $m) === 1 ? $marks[$m[1]] ?? null : self::text($tree, $marks);
        }

        return is_array($tree) ? array_map(fn (mixed $child): mixed => self::tree($child, $marks), $tree) : $tree;
    }

    /** Codificado para la dirección, sin tocar las marcas del chat: su valor se codifica al llenarlas. */
    private static function encoded(string $value): string
    {
        $parts = preg_split(self::LIVE, $value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$value];

        return implode('', array_map(fn (string $part, int $i): string => $i % 2 === 1 ? $part : rawurlencode($part), $parts, array_keys($parts)));
    }

    private static function plain(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
