<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Las imágenes de la marca (logo claro, logo oscuro, ícono y favicon): se revisan por su contenido (no por la extensión
 * ni el tipo que dice el navegador), se guardan en el disco privado `local` bajo `brand/` con el hash del contenido en
 * el nombre y se sirven por `/marca/{archivo}` (caché de un año: un archivo nuevo es otro nombre).
 *
 * - PNG, WebP y SVG (sin scripts, `SvgSanitizer`); ICO solo para el favicon.
 * - Logos e ícono hasta 1 MB, favicon hasta 256 KB, nada de más de 4000 px.
 * - El ícono es cuadrado y de 192 px o más (de él salen los PNG de 192 y 512 px de la app instalada); el favicon,
 *   cuadrado y de 16 px o más.
 */
final class BrandAssets
{
    public const DIR = 'brand';

    public const MAX_BYTES = ['logo_light' => 1048576, 'logo_dark' => 1048576, 'icon' => 1048576, 'favicon' => 262144];

    public const MAX_PIXELS = 4000;

    public const MIME = ['png' => 'image/png', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];

    /** El nombre que puede tener un archivo de la marca (la ruta pública solo sirve estos). */
    public const FILE_PATTERN = '(?:logo-light|logo-dark|icon|icon-192|icon-512|favicon)-[a-f0-9]{16}\.(?:png|webp|svg|ico)';

    /**
     * Revisa el archivo: el tipo por su contenido, el peso, el tamaño y la forma.
     *
     * @return array{ok: true, ext: string, width: float, height: float, warnings: list<string>}|array{ok: false, error: string}
     */
    public static function inspect(string $kind, string $bytes): array
    {
        $max = self::MAX_BYTES[$kind];
        if (strlen($bytes) === 0) {
            return ['ok' => false, 'error' => __('El archivo está vacío.')];
        }
        if (strlen($bytes) > $max) {
            return ['ok' => false, 'error' => __('El archivo pesa más de :size.', ['size' => $max >= 1048576 ? '1 MB' : '256 KB'])];
        }
        $ext = self::detect($bytes);
        if ($ext === null || ($ext === 'ico' && $kind !== 'favicon')) {
            return ['ok' => false, 'error' => $kind === 'favicon'
                ? __('Sube un PNG, WebP, SVG o ICO.')
                : __('Sube un PNG, WebP o SVG.')];
        }

        if ($ext === 'svg') {
            $problems = SvgSanitizer::problems($bytes);
            if ($problems !== []) {
                return ['ok' => false, 'error' => SvgSanitizer::reasons()[$problems[0]]];
            }
            $size = SvgSanitizer::size($bytes);
            if ($size === null) {
                return ['ok' => false, 'error' => __('El SVG no dice su tamaño (viewBox o ancho y alto).')];
            }
            [$w, $h] = $size;
        } elseif ($ext === 'ico') {
            $size = self::icoSize($bytes);
            if ($size === null) {
                return ['ok' => false, 'error' => __('El archivo ICO no se puede leer.')];
            }
            [$w, $h] = $size;
        } else {
            $info = @getimagesizefromstring($bytes);
            if ($info === false || @imagecreatefromstring($bytes) === false) {
                return ['ok' => false, 'error' => __('La imagen no se puede leer. Prueba exportarla de nuevo.')];
            }
            [$w, $h] = [(float) $info[0], (float) $info[1]];
            if ($w > self::MAX_PIXELS || $h > self::MAX_PIXELS) {
                return ['ok' => false, 'error' => __('La imagen mide más de :max px de lado.', ['max' => self::MAX_PIXELS])];
            }
        }

        $warnings = [];
        $square = abs($w - $h) <= max(1.0, 0.02 * max($w, $h));
        if ($kind === 'icon' || $kind === 'favicon') {
            if (! $square) {
                return ['ok' => false, 'error' => __('Debe ser cuadrado (mide :w × :h).', ['w' => (int) round($w), 'h' => (int) round($h)])];
            }
            if ($ext !== 'svg' && $kind === 'icon' && $w < 192) {
                return ['ok' => false, 'error' => __('El ícono debe medir al menos 192 × 192 px.')];
            }
            if ($ext !== 'svg' && $kind === 'favicon' && $w < 16) {
                return ['ok' => false, 'error' => __('El favicon debe medir al menos 16 × 16 px.')];
            }
            if ($kind === 'icon' && $ext !== 'svg' && $w < 512) {
                $warnings[] = __('El ícono mide menos de 512 px: en la pantalla de inicio del celular se puede ver borroso.');
            }
            if ($kind === 'icon' && $ext === 'svg') {
                $warnings[] = __('Con un ícono SVG, algunos celulares Android no lo usan para la app instalada. Para eso, sube un PNG de 512 px.');
            }
        } elseif ($ext !== 'svg' && $h < 24) {
            return ['ok' => false, 'error' => __('El logo es muy pequeño: debe medir al menos 24 px de alto.')];
        }

        return ['ok' => true, 'ext' => $ext, 'width' => $w, 'height' => $h, 'warnings' => $warnings];
    }

    /** El tipo por los primeros bytes (o por la etiqueta `<svg`), o null si no es uno de los aceptados. */
    public static function detect(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (strlen($bytes) > 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (strlen($bytes) > 22 && str_starts_with($bytes, "\x00\x00\x01\x00")) {
            return 'ico';
        }
        $head = ltrim(substr($bytes, 0, 2048), "\xEF\xBB\xBF \t\r\n");
        if ((str_starts_with($head, '<?xml') || str_starts_with($head, '<svg') || str_starts_with($head, '<!--')) && preg_match('/<svg[\s>]/i', $head) === 1) {
            return 'svg';
        }

        return null;
    }

    /**
     * Guarda el archivo y, si es el ícono en PNG o WebP, sus PNG de 192 y 512 px (un ícono SVG deja los dos vacíos).
     *
     * @return array<string, string|null> columna → nombre del archivo
     */
    public static function store(string $kind, string $bytes, string $ext): array
    {
        $hash = substr(hash('sha256', $bytes), 0, 16);
        $base = str_replace('_', '-', $kind);
        $name = "{$base}-{$hash}.{$ext}";
        Storage::disk('local')->put(self::DIR.'/'.$name, $bytes);
        $files = [$kind => $name];
        if ($kind === 'icon') {
            $files['icon_192'] = null;
            $files['icon_512'] = null;
            if ($ext !== 'svg' && ($image = @imagecreatefromstring($bytes)) instanceof GdImage) {
                foreach ([192, 512] as $px) {
                    $png = self::squarePng($image, $px);
                    $file = "icon-{$px}-".substr(hash('sha256', $png), 0, 16).'.png';
                    Storage::disk('local')->put(self::DIR.'/'.$file, $png);
                    $files["icon_{$px}"] = $file;
                }
            }
        }

        return $files;
    }

    /** Borra los archivos que ya no usa nadie (después de reemplazar o volver a fábrica). */
    public static function prune(PlatformBrand $brand): void
    {
        $keep = array_filter([$brand->logoLight, $brand->logoDark, $brand->icon, $brand->icon192, $brand->icon512, $brand->favicon]);
        foreach (Storage::disk('local')->files(self::DIR) as $path) {
            $file = basename($path);
            if (! in_array($file, $keep, true) && preg_match('/^'.self::FILE_PATTERN.'$/', $file) === 1) {
                Storage::disk('local')->delete($path);
            }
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

    public static function mimeOf(string $file): string
    {
        return self::MIME[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
    }

    /** @return array{0: float, 1: float}|null el tamaño más grande de un ICO */
    private static function icoSize(string $bytes): ?array
    {
        $count = unpack('v', substr($bytes, 4, 2))[1] ?? 0;
        if ($count < 1 || $count > 64 || strlen($bytes) < 6 + 16 * $count) {
            return null;
        }
        $best = null;
        for ($i = 0; $i < $count; $i++) {
            $w = ord($bytes[6 + 16 * $i]) ?: 256;
            $h = ord($bytes[7 + 16 * $i]) ?: 256;
            if ($best === null || $w > $best[0]) {
                $best = [(float) $w, (float) $h];
            }
        }

        return $best;
    }

    /**
     * El ícono en un PNG cuadrado de `px`, con su transparencia.
     *
     * @param  192|512  $px
     */
    private static function squarePng(GdImage $source, int $px): string
    {
        $canvas = imagecreatetruecolor($px, $px);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $px, $px, imagesx($source), imagesy($source));
        imagealphablending($canvas, false);
        ob_start();
        imagepng($canvas, null, 9);

        return (string) ob_get_clean();
    }
}
