<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * El logo del negocio (kit de marca, 0.30.0): lo que sube la persona o lo que se bajó de su web. Se revisa por su
 * contenido (no por la extensión ni el tipo que dice el navegador) y se **vuelve a codificar** con GD a PNG: así no
 * lleva metadatos (EXIF, GPS, programa con que se hizo) y los correos lo muestran en todos los clientes (un SVG no).
 *
 * - PNG, JPG, WebP o GIF de hasta 2 MB y 4000 px de lado; al menos 24 px de alto.
 * - Se guarda achicado a `MAX_WIDTH` × `MAX_HEIGHT` (sobra para un encabezado de correo o un chat) en el disco privado
 *   `local` bajo `brand/negocios/` con un nombre que lleva el hash del espacio de trabajo y del contenido, y se sirve
 *   por `/marca/negocio/{archivo}` (público, caché de un año: un logo nuevo es otro nombre).
 */
final class BrandLogo
{
    public const DIR = 'brand/negocios';

    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_PIXELS = 4000;

    public const MIN_HEIGHT = 24;

    public const MAX_WIDTH = 800;

    public const MAX_HEIGHT = 400;

    /** El nombre que puede tener un logo (la ruta pública solo sirve estos). */
    public const FILE_PATTERN = 'logo-[a-f0-9]{24}\.png';

    /**
     * Revisa la imagen y la deja como PNG sin metadatos.
     *
     * @return array{ok: true, png: string, width: int, height: int}|array{ok: false, error: string}
     */
    public static function prepare(string $bytes): array
    {
        if ($bytes === '') {
            return ['ok' => false, 'error' => __('El archivo está vacío.')];
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            return ['ok' => false, 'error' => __('El logo pesa más de 2 MB.')];
        }
        if (! self::isRaster($bytes)) {
            return ['ok' => false, 'error' => __('Sube el logo en PNG, JPG o WebP (los correos no muestran SVG).')];
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            return ['ok' => false, 'error' => __('La imagen no se puede leer. Prueba exportarla de nuevo.')];
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w > self::MAX_PIXELS || $h > self::MAX_PIXELS) {
            return ['ok' => false, 'error' => __('La imagen mide más de :max px de lado.', ['max' => self::MAX_PIXELS])];
        }
        if ($h < self::MIN_HEIGHT) {
            return ['ok' => false, 'error' => __('El logo es muy pequeño: debe medir al menos 24 px de alto.')];
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            return ['ok' => false, 'error' => __('La imagen no se puede leer. Prueba exportarla de nuevo.')];
        }
        $scale = min(1.0, self::MAX_WIDTH / $w, self::MAX_HEIGHT / $h);
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $canvas = imagecreatetruecolor($tw, $th);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $tw, $th, $w, $h);
        imagealphablending($canvas, false);
        ob_start();
        imagepng($canvas, null, 9);
        $png = (string) ob_get_clean();

        return ['ok' => true, 'png' => $png, 'width' => $tw, 'height' => $th];
    }

    /** PNG, JPG, WebP o GIF por los primeros bytes. */
    public static function isRaster(string $bytes): bool
    {
        return str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
            || str_starts_with($bytes, "\xFF\xD8\xFF")
            || (strlen($bytes) > 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP')
            || str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a');
    }

    /** Guarda el PNG ya preparado y devuelve el nombre del archivo. */
    public static function store(string $workspaceId, string $png): string
    {
        $name = 'logo-'.substr(hash('sha256', $workspaceId.'|'.$png), 0, 24).'.png';
        Storage::disk('local')->put(self::DIR.'/'.$name, $png);

        return $name;
    }

    public static function delete(?string $file): void
    {
        if (is_string($file) && preg_match('/^'.self::FILE_PATTERN.'$/', $file) === 1) {
            Storage::disk('local')->delete(self::DIR.'/'.$file);
        }
    }

    public static function exists(string $file): bool
    {
        return preg_match('/^'.self::FILE_PATTERN.'$/', $file) === 1 && Storage::disk('local')->exists(self::DIR.'/'.$file);
    }

    public static function path(string $file): string
    {
        return Storage::disk('local')->path(self::DIR.'/'.$file);
    }

    /** La dirección pública (la del panel: los correos y los widgets la piden desde afuera). */
    public static function url(string $file): string
    {
        return rtrim((string) config('igr.urls.app', config('app.url')), '/').'/marca/negocio/'.$file;
    }
}
