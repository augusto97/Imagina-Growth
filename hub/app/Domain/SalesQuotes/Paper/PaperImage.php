<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Paper;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BrandLogo;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Las imágenes de una cotización en papel (0.92.0): sobre blanco, del tamaño en que se imprimen y dentro del archivo. Quien arma el PDF no baja nada de
 * internet, y una imagen con partes transparentes le toma varios segundos.
 */
final class PaperImage
{
    /** El logo que el negocio subió, o null si no hay o si en papel blanco no se vería (un logo blanco). Entonces va el nombre. */
    public static function logo(Workspace $ws): ?string
    {
        $file = BrandKit::logoFile($ws);

        return $file !== null ? self::flat((string) Storage::disk('local')->get(BrandLogo::DIR.'/'.$file), 480, 160) : null;
    }

    /** La firma hecha con el dedo. */
    public static function signature(string $dataUrl): ?string
    {
        $bytes = str_starts_with($dataUrl, 'data:image/png;base64,') ? base64_decode(substr($dataUrl, 22), true) : false;

        return is_string($bytes) ? self::flat($bytes, 480, 200) : null;
    }

    private static function flat(string $bytes, int $maxWidth, int $maxHeight): ?string
    {
        $size = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        $image = $size !== false && $size[0] > 0 && $size[1] > 0 && max($size[0], $size[1]) <= BrandLogo::MAX_PIXELS ? @imagecreatefromstring($bytes) : false;
        if (! $image instanceof GdImage || $size === false) {
            return null;
        }
        $scale = min(1.0, $maxWidth / $size[0], $maxHeight / $size[1]);
        [$w, $h] = [max(1, (int) round($size[0] * $scale)), max(1, (int) round($size[1] * $scale))];
        $paper = imagecreatetruecolor($w, $h);
        imagefill($paper, 0, 0, (int) imagecolorallocate($paper, 255, 255, 255));
        imagecopyresampled($paper, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        if (! self::visible($paper, $w, $h)) {
            return null;
        }
        ob_start();
        imagepng($paper, null, 6);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /** ¿Tiene algo que se distinga del papel? */
    private static function visible(GdImage $paper, int $w, int $h): bool
    {
        $small = imagecreatetruecolor(48, 24);
        imagecopyresampled($small, $paper, 0, 0, 0, 0, 48, 24, $w, $h);
        for ($x = 0; $x < 48; $x++) {
            for ($y = 0; $y < 24; $y++) {
                $c = (int) imagecolorat($small, $x, $y);
                if (0.299 * ($c >> 16 & 255) + 0.587 * ($c >> 8 & 255) + 0.114 * ($c & 255) < 200) {
                    return true;
                }
            }
        }

        return false;
    }
}
