<?php

declare(strict_types=1);

namespace App\Support\Net;

/**
 * Descomprime gzip con un tope real de bytes (0.85.0): un archivo de 1 MB que crece a gigas se corta al pasarlo (`ResponseTooLarge`),
 * no después de tenerlo entero en memoria.
 */
final class Gunzip
{
    private const CHUNK = 8192;

    public static function looksLike(string $data): bool
    {
        return str_starts_with($data, "\x1f\x8b");
    }

    /** Lo descomprimido, o null si está dañado. */
    public static function upTo(string $data, int $maxBytes): ?string
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            return null;
        }
        $out = '';
        foreach (str_split($data, self::CHUNK) as $chunk) {
            $piece = @inflate_add($context, $chunk);
            if ($piece === false) {
                return null;
            }
            $out .= $piece;
            if (strlen($out) > $maxBytes) {
                throw new ResponseTooLarge($maxBytes);
            }
        }

        return $out;
    }
}
