<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

use GdImage;
use Illuminate\Support\Facades\Cache;

/**
 * Los íconos en PNG de la app instalada (manifiesto) y de la pantalla de inicio de iOS.
 *
 * Android le pone su forma (círculo, gota, cuadro redondeado) a un ícono `maskable`; uno solo `any` lo achica y le
 * pone fondo blanco: el borde blanco que se veía en el celular (0.36.2). Por eso el manifiesto lleva los dos:
 *
 * - **Generado** (`/marca/auto.png?c=RRGGBB&l=A&s=192|512&m=1`): la misma marca de `BrandMark` (la línea que sube o
 *   la inicial) dibujada con GD. `m=1` llena todo el cuadro con el color (lo dibujado queda dentro de la zona segura,
 *   el círculo del 80 %); sin `m`, el cuadro con las esquinas redondeadas del SVG y el resto transparente.
 * - **Subido** (`/marca/adaptable/{icon-192|icon-512}`): el PNG del ícono de Plataforma → Marca sobre un fondo que
 *   llena el cuadro: el color de su borde (un ícono cuadrado o con esquinas redondeadas queda igual, sin esquinas
 *   transparentes) o, si el borde es transparente (un logo suelto), blanco con el logo achicado a la zona segura.
 *
 * Los dos dependen solo de la URL o del nombre del archivo (que lleva el hash del contenido): caché para siempre.
 */
final class AppIcons
{
    public const SIZES = [192, 512];

    public const MASKABLE_FILE_PATTERN = 'icon-(?:192|512)-[a-f0-9]{16}\.png';

    /** Lo que ocupa un logo suelto dentro del ícono adaptable: queda en la zona segura de Android. */
    private const LOOSE_SCALE = 0.68;

    /** Se dibuja a este tamaño y se achica: bordes suaves (GD no suaviza las líneas gruesas). */
    private const WORK = 1024;

    private const FONT = 'vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf';

    /** @param  192|512  $px */
    public static function markUrl(string $color, ?string $name, int $px, bool $maskable): string
    {
        $query = ['c' => strtoupper(ltrim($color, '#'))];
        if ($name !== null && ($initial = BrandMark::initial($name)) !== null) {
            $query['l'] = $initial;
        }
        $query['s'] = $px;
        if ($maskable) {
            $query['m'] = 1;
        }

        return '/marca/auto.png?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public static function maskableUrl(string $file): string
    {
        return '/marca/adaptable/'.$file;
    }

    /**
     * Los íconos del manifiesto para la marca generada: 192 y 512 px, cada uno `any` y `maskable`.
     *
     * @return list<array<string, string>>
     */
    public static function markIcons(string $color, ?string $name): array
    {
        $icons = [];
        foreach ([false, true] as $maskable) {
            foreach (self::SIZES as $px) {
                $icons[] = ['src' => self::markUrl($color, $name, $px, $maskable), 'sizes' => "{$px}x{$px}", 'type' => 'image/png', 'purpose' => $maskable ? 'maskable' : 'any'];
            }
        }

        return $icons;
    }

    /**
     * El PNG de la marca generada (cacheado por sus parámetros).
     *
     * @param  192|512  $px
     */
    public static function markPng(string $color, ?string $initial, int $px, bool $maskable): string
    {
        $hex = strtoupper(ltrim($color, '#'));
        $key = 'brand:app-icon:v1:'.$hex.':'.($initial ?? '').':'.$px.':'.($maskable ? 'm' : 'a');

        return (string) base64_decode((string) Cache::rememberForever($key, fn (): string => base64_encode(self::drawMark('#'.$hex, $initial, $px, $maskable))), true);
    }

    /** El ícono subido como ícono adaptable, o null si el archivo no es un PNG de 192 o 512 de la marca. */
    public static function maskablePng(string $file): ?string
    {
        if (preg_match('/^'.self::MASKABLE_FILE_PATTERN.'$/', $file) !== 1 || ! BrandAssets::exists($file)) {
            return null;
        }
        $png = Cache::rememberForever('brand:app-icon:v1:maskable:'.$file, function () use ($file): string {
            $source = @imagecreatefromstring((string) file_get_contents(BrandAssets::path($file)));

            return $source instanceof GdImage ? base64_encode(self::fill($source)) : '';
        });

        return $png !== '' ? (string) base64_decode((string) $png, true) : null;
    }

    /** @param  192|512  $px */
    private static function drawMark(string $hex, ?string $initial, int $px, bool $maskable): string
    {
        $w = self::WORK;
        $k = $w / 32;
        $img = self::canvas($w);
        [$r, $g, $b] = self::rgb($hex);
        $tile = (int) imagecolorallocate($img, $r, $g, $b);
        if ($maskable) {
            imagefilledrectangle($img, 0, 0, $w - 1, $w - 1, $tile);
        } else {
            self::roundedSquare($img, $w, (int) round(8 * $k), $tile);
        }
        imagealphablending($img, true);
        [$fr, $fg, $fb] = self::rgb(BrandMark::foreground($hex));
        $ink = (int) imagecolorallocate($img, $fr, $fg, $fb);
        $font = base_path(self::FONT);
        if ($initial !== null && BrandMark::validInitial($initial) && function_exists('imagettftext') && is_file($font)) {
            self::letter($img, $initial, $font, 17 * $k, $w / 2, $w / 2, $ink);
        } else {
            // La línea que sube del SVG: M9 21.5 → 14 15 → 18 18.5 → 23 11, trazo de 2,4 con puntas redondas.
            $points = [[9, 21.5], [14, 15], [18, 18.5], [23, 11]];
            $half = 1.2 * $k;
            for ($i = 0; $i < 3; $i++) {
                [$x1, $y1] = [$points[$i][0] * $k, $points[$i][1] * $k];
                [$x2, $y2] = [$points[$i + 1][0] * $k, $points[$i + 1][1] * $k];
                $len = hypot($x2 - $x1, $y2 - $y1);
                $nx = -($y2 - $y1) / $len * $half;
                $ny = ($x2 - $x1) / $len * $half;
                imagefilledpolygon($img, array_map(fn (float $v): int => (int) round($v), [$x1 + $nx, $y1 + $ny, $x2 + $nx, $y2 + $ny, $x2 - $nx, $y2 - $ny, $x1 - $nx, $y1 - $ny]), $ink);
            }
            foreach ($points as [$x, $y]) {
                imagefilledellipse($img, (int) round($x * $k), (int) round($y * $k), (int) round(2.4 * $k), (int) round(2.4 * $k), $ink);
            }
            imagefilledellipse($img, (int) round(23 * $k), (int) round(11 * $k), (int) round(4 * $k), (int) round(4 * $k), $ink);
        }

        return self::shrink($img, $px);
    }

    /** El ícono subido sobre un fondo que llena el cuadro (ver la cabecera). */
    private static function fill(GdImage $source): string
    {
        $w = imagesx($source);
        $h = imagesy($source);
        $px = max($w, $h);
        // Sin poder leer el borde, se toma como transparente (fondo blanco).
        $probe = imagecolorat($source, intdiv($w, 2), max(1, (int) round($h * 0.03)));
        $probe = $probe === false ? 0x7F000000 : $probe;
        $opaque = (($probe >> 24) & 0x7F) <= 8;
        $canvas = imagecreatetruecolor($px, $px);
        $bg = $opaque ? (int) imagecolorallocate($canvas, self::byte($probe >> 16), self::byte($probe >> 8), self::byte($probe)) : (int) imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $px - 1, $px - 1, $bg);
        imagealphablending($canvas, true);
        $size = $opaque ? $px : (int) round($px * self::LOOSE_SCALE);
        $offset = intdiv($px - $size, 2);
        imagecopyresampled($canvas, $source, $offset, $offset, 0, 0, $size, $size, $w, $h);

        return self::png($canvas);
    }

    private static function letter(GdImage $img, string $initial, string $font, float $sizePx, float $cx, float $cy, int $ink): void
    {
        $pt = $sizePx * 0.75; // GD mide en puntos a 96 ppp
        $box = imagettfbbox($pt, 0, $font, $initial);
        if ($box === false) {
            return;
        }
        $minX = min($box[0], $box[6]);
        $maxX = max($box[2], $box[4]);
        $minY = min($box[5], $box[7]);
        $maxY = max($box[1], $box[3]);
        $x = $cx - ($minX + ($maxX - $minX) / 2);
        $y = $cy - ($minY + ($maxY - $minY) / 2);
        imagettftext($img, $pt, 0, (int) round($x), (int) round($y), $ink, $font, $initial);
    }

    /** @param  int<1, max>  $px */
    private static function canvas(int $px): GdImage
    {
        $img = imagecreatetruecolor($px, $px);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));

        return $img;
    }

    private static function roundedSquare(GdImage $img, int $w, int $radius, int $color): void
    {
        imagefilledrectangle($img, $radius, 0, $w - 1 - $radius, $w - 1, $color);
        imagefilledrectangle($img, 0, $radius, $w - 1, $w - 1 - $radius, $color);
        foreach ([[$radius, $radius], [$w - 1 - $radius, $radius], [$radius, $w - 1 - $radius], [$w - 1 - $radius, $w - 1 - $radius]] as [$x, $y]) {
            imagefilledellipse($img, $x, $y, 2 * $radius, 2 * $radius, $color);
        }
    }

    /** @param  192|512  $px */
    private static function shrink(GdImage $img, int $px): string
    {
        $out = self::canvas($px);
        imagealphablending($out, false);
        imagecopyresampled($out, $img, 0, 0, 0, 0, $px, $px, imagesx($img), imagesy($img));

        return self::png($out);
    }

    private static function png(GdImage $img): string
    {
        imagesavealpha($img, true);
        ob_start();
        imagepng($img, null, 9);

        return (string) ob_get_clean();
    }

    /** @return array{0: int<0, 255>, 1: int<0, 255>, 2: int<0, 255>} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [self::byte((int) hexdec(substr($hex, 0, 2))), self::byte((int) hexdec(substr($hex, 2, 2))), self::byte((int) hexdec(substr($hex, 4, 2)))];
    }

    /** @return int<0, 255> */
    private static function byte(int $value): int
    {
        return $value & 0xFF;
    }
}
