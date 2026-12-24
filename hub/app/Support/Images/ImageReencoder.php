<?php

declare(strict_types=1);

namespace App\Support\Images;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * **La** forma de recibir una imagen que sube un negocio para mostrarla en público (el logo y la imagen de una página
 * de captura, la imagen de un widget): se valida por contenido (JPG, PNG o WebP), por peso y por pixeles, se reduce y se
 * vuelve a codificar con GD (PNG si tiene transparencia, si no JPEG). Volver a codificar descarta todos los metadatos
 * (EXIF, GPS) y cualquier cosa escondida en el archivo; por eso antes se endereza (0.87.0, `upright`): el giro de una foto de
 * celular va en esos metadatos.
 */
final class ImageReencoder
{
    private const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public static function supported(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg') && function_exists('imagepng');
    }

    /**
     * @return array{bytes: string, ext: 'jpg'|'png'}
     *
     * @throws InvalidArgumentException con el mensaje para la persona
     */
    public static function reencode(UploadedFile $file, int $maxKb, int $maxPixels, int $maxSide, int $jpegQuality): array
    {
        $path = $file->getRealPath();
        if (! self::supported() || $path === false || ! is_file($path)) {
            throw new InvalidArgumentException(__('No pudimos leer la imagen.'));
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! in_array($mime, self::MIMES, true)) {
            throw new InvalidArgumentException(__('Sube una imagen JPG, PNG o WebP.'));
        }
        if ((int) $file->getSize() > $maxKb * 1024) {
            throw new InvalidArgumentException(__('La imagen pesa más de :mb MB.', ['mb' => intdiv($maxKb, 1024)]));
        }
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $maxPixels < $info[0] * $info[1]) {
            throw new InvalidArgumentException(__('La imagen está dañada o es demasiado grande.'));
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if ($src === false) {
            throw new InvalidArgumentException(__('La imagen está dañada o es demasiado grande.'));
        }
        $img = self::upright(self::fit($src, $maxSide), $mime === 'image/jpeg' ? $path : null);
        $alpha = $mime !== 'image/jpeg' && self::hasAlpha($img);
        ob_start();
        $alpha ? imagepng($img, null, 8) : imagejpeg($img, null, $jpegQuality);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return ['bytes' => $bytes, 'ext' => $alpha ? 'png' : 'jpg'];
    }

    /** Endereza una foto según la orientación que guardó la cámara (EXIF), antes de perder los metadatos. Solo los JPEG la traen. */
    public static function upright(\GdImage $img, ?string $jpegPath): \GdImage
    {
        if ($jpegPath === null || ! function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($jpegPath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $rotated = match ($orientation) {
            3 => imagerotate($img, 180, 0),
            5, 6 => imagerotate($img, -90, 0),
            7, 8 => imagerotate($img, 90, 0),
            default => $img,
        };
        if ($rotated === false) {
            return $img;
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($rotated, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        return $rotated;
    }

    private static function fit(\GdImage $src, int $maxSide): \GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $maxSide / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($dst === false) {
            return $src;
        }
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, (int) imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);

        return $dst;
    }

    /** ¿Tiene algún pixel transparente? (se muestrea una rejilla para no recorrer toda la imagen). */
    private static function hasAlpha(\GdImage $img): bool
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $step = max(1, (int) floor(min($w, $h) / 40));
        for ($x = 0; $x < $w; $x += $step) {
            for ($y = 0; $y < $h; $y += $step) {
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
