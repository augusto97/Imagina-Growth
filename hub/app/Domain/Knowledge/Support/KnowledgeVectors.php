<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

/**
 * Cómo se guardan y se comparan los vectores de la biblioteca (0.7.0): float32 empaquetados en un BLOB y coseno como
 * producto punto (los vectores llegan con norma 1). Un trozo largo se parte en ventanas que el modelo sí lee enteras
 * (`windows`) y su vector es el promedio de las ventanas, otra vez con norma 1 (`mean`).
 */
final class KnowledgeVectors
{
    /** @param list<float> $vector */
    public static function pack(array $vector): string
    {
        return pack('g*', ...$vector);
    }

    /** @return list<float> */
    public static function unpack(string $binary): array
    {
        $values = unpack('g*', $binary);

        return $values === false ? [] : array_values(array_map('floatval', $values));
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            $sum += $a[$i] * $b[$i];
        }

        return $sum;
    }

    /**
     * El promedio de varios vectores, con norma 1.
     *
     * @param  list<list<float>>  $vectors
     * @return list<float>
     */
    public static function mean(array $vectors): array
    {
        if ($vectors === []) {
            return [];
        }
        $dims = count($vectors[0]);
        $sum = array_fill(0, $dims, 0.0);
        foreach ($vectors as $v) {
            for ($i = 0; $i < $dims; $i++) {
                $sum[$i] += (float) ($v[$i] ?? 0.0);
            }
        }
        $norm = sqrt(array_sum(array_map(fn (float $x) => $x * $x, $sum)));

        return array_values($norm > 0 ? array_map(fn (float $x) => $x / $norm, $sum) : $sum);
    }

    /**
     * El texto de un trozo en ventanas de `$words` palabras, cada una con el título de su sección (como mucho 6).
     *
     * @return list<string>
     */
    public static function windows(?string $heading, string $text, int $words): array
    {
        $tokens = preg_split('/\s+/u', trim($text)) ?: [];
        $tokens = array_values(array_filter($tokens, fn (string $t) => $t !== ''));
        $prefix = $heading !== null && trim($heading) !== '' ? trim($heading).': ' : '';
        if ($tokens === []) {
            return $prefix !== '' ? [rtrim($prefix, ': ')] : [];
        }
        $out = [];
        foreach (array_chunk($tokens, max(10, $words)) as $part) {
            $out[] = $prefix.implode(' ', $part);
            if (count($out) === 6) {
                break;
            }
        }

        return $out;
    }
}
