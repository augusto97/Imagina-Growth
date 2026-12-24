<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

/** ¿La firma hecha con el dedo tiene trazos? (0.92.0). Un recuadro en blanco también es una imagen, y no es una firma. */
final class SignatureImage
{
    /** Más grande no la hace la página: no se abre. */
    private const MAX_SIDE = 2000;

    public static function drawn(string $dataUrl): bool
    {
        $bytes = str_starts_with($dataUrl, 'data:image/png;base64,') ? base64_decode(substr($dataUrl, 22), true) : false;
        $size = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if (! is_string($bytes) || $size === false || $size[2] !== IMAGETYPE_PNG || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > self::MAX_SIDE) {
            return false;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return false;
        }
        // En pequeño, cualquier trazo deja puntos oscuros que no son transparentes.
        [$w, $h] = [min($size[0], 120), min($size[1], 60)];
        $small = imagecreatetruecolor($w, $h);
        imagealphablending($small, false);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        $ink = 0;
        for ($x = 0; $x < $w; $x++) {
            for ($y = 0; $y < $h; $y++) {
                $c = (int) imagecolorat($small, $x, $y);
                $dark = (($c >> 16 & 255) + ($c >> 8 & 255) + ($c & 255)) / 3 < 200;
                if ($dark && ($c >> 24 & 127) < 115 && ++$ink >= 8) {
                    return true;
                }
            }
        }

        return false;
    }
}
