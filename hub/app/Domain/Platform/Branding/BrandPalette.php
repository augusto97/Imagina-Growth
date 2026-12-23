<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

/**
 * Los tokens de la marca del panel (primary, su texto, el acento, el tinte y el anillo del foco) a partir de un color,
 * en claro y en oscuro, con AA garantizado (docs/diseno/rediseno-v4.md §10): si el color no da 4,5:1 sobre las
 * superficies de app.css, se mueve su luminosidad en pasos de 0,005 hasta que sí, y se avisa con el color ajustado. El
 * texto de los botones se elige solo (el de más contraste). `resources/js/lib/brandPalette.ts` hace exactamente lo
 * mismo (los dos leen `tests/fixtures/branding/palettes.json`): un cambio en uno sin el otro rompe las pruebas.
 *
 * Cada color es [L, C, H] en OKLCH, redondeado como va al CSS (L y C con tres decimales, H con uno) y medido ya
 * redondeado, así lo que se prueba es lo que se pinta.
 */
final class BrandPalette
{
    /** El color de fábrica (iris): con él no se inyectan colores y manda app.css. */
    public const FACTORY_PRIMARY = '#6051D9';

    /** Esquinas: rectas, suaves (las de fábrica) y redondas. */
    public const RADII = ['sharp' => '0.375rem', 'soft' => '0.75rem', 'round' => '1rem'];

    /** Lo que se pide para texto (AA, 4,5:1, con margen para el redondeo a hexadecimal) y para el anillo del foco (3:1). */
    public const TEXT = 4.6;

    public const RING = 3.2;

    /**
     * Las superficies de app.css sobre las que la marca va como texto (enlaces, íconos, la pastilla activa): tarjeta,
     * fondo, barra lateral, popover, los grises tenues y el hover. El tinte de la marca se suma al calcularlo.
     */
    public const SURFACES = [
        'light' => [[1.0, 0.0, 0.0], [0.984, 0.003, 285.0], [0.957, 0.008, 285.0], [0.966, 0.005, 285.0], [0.955, 0.007, 285.0], [0.951, 0.007, 285.0]],
        'dark' => [[0.205, 0.01, 285.0], [0.165, 0.008, 285.0], [0.232, 0.012, 285.0], [0.128, 0.008, 285.0], [0.24, 0.009, 285.0], [0.25, 0.01, 285.0], [0.26, 0.01, 285.0]],
    ];

    /** La tarjeta de cada tema: el anillo del foco se mide contra ella. */
    public const CARD = ['light' => [1.0, 0.0, 0.0], 'dark' => [0.205, 0.01, 285.0]];

    public const TOKENS = ['primary', 'primary-foreground', 'brand-2', 'brand-soft', 'brand-soft-foreground', 'ring'];

    /**
     * @return array{
     *     light: array<string, array{0: float, 1: float, 2: float}>,
     *     dark: array<string, array{0: float, 1: float, 2: float}>,
     *     adjusted: array{primary: bool, accent: bool},
     *     swatches: array{primary: string, accent: string|null}
     * }
     */
    public static function derive(string $primary, ?string $accent = null): array
    {
        [$l, $c, $h] = self::hexToOklch($primary);
        $accentLch = $accent !== null ? self::hexToOklch($accent) : null;
        $fgLight = self::point(0.99, min(0.004, $c), $h);
        $fgDark = self::point(0.17, min(0.03, $c * 0.15), $h);

        // Claro: primero el tinte (también es superficie del texto) y el color se oscurece hasta leerse.
        $softL = self::point(0.962, min(0.024, $c * 0.12), $h);
        [$primaryL, $movedPrimary] = self::readable([$l, $c, $h], [...self::SURFACES['light'], $softL, $fgLight], -1);

        $base2 = $accentLch ?? [$primaryL[0] + 0.02, min($primaryL[1] * 1.1, 0.3), $h + 18];
        [$brand2L, $movedAccent] = self::readable($base2, [...self::SURFACES['light'], $fgLight], -1);
        [$ringL] = self::readable([$primaryL[0] + 0.03, $primaryL[1] * 0.95, $h], [self::CARD['light']], -1, self::RING);
        [$softFgL] = self::readable([min(0.45, $primaryL[0] - 0.08), min($primaryL[1] * 0.95, 0.19), $h], [$softL, self::CARD['light']], -1);

        // Oscuro: más claro y con menos croma, hasta leerse sobre las superficies oscuras (y su tinte).
        $softD = self::point(0.28, min(0.055, $c * 0.4), $h);
        [$primaryD] = self::readable([max(0.72, $l), $c * 0.68, $h], [...self::SURFACES['dark'], $softD, $fgDark], 1);

        $base2d = $accentLch !== null
            ? [max(0.72, $accentLch[0]), $accentLch[1] * 0.68, $accentLch[2]]
            : [$primaryD[0] - 0.01, min($primaryD[1] * 1.1, 0.3), $h + 23];
        [$brand2D] = self::readable($base2d, [...self::SURFACES['dark'], $fgDark], 1);
        [$ringD] = self::readable([$primaryD[0] - 0.05, $primaryD[1], $h], [self::CARD['dark']], 1, self::RING);
        [$softFgD] = self::readable([0.86, min(0.08, $c * 0.6), $h], [$softD, self::CARD['dark']], 1);

        return [
            'light' => [
                'primary' => $primaryL,
                'primary-foreground' => self::foreground($primaryL, $fgLight, $fgDark),
                'brand-2' => $brand2L,
                'brand-soft' => $softL,
                'brand-soft-foreground' => $softFgL,
                'ring' => $ringL,
            ],
            'dark' => [
                'primary' => $primaryD,
                'primary-foreground' => self::foreground($primaryD, $fgLight, $fgDark),
                'brand-2' => $brand2D,
                'brand-soft' => $softD,
                'brand-soft-foreground' => $softFgD,
                'ring' => $ringD,
            ],
            'adjusted' => ['primary' => $movedPrimary, 'accent' => $accentLch !== null && $movedAccent],
            'swatches' => [
                'primary' => self::oklchToHex(...$primaryL),
                'accent' => $accentLch !== null ? self::oklchToHex(...$brand2L) : null,
            ],
        ];
    }

    /**
     * El bloque `<style>` del panel: `html:root` y `html.dark` (especificidad 0,1,1) ganan a `:root` y `.dark` de
     * app.css sin `!important`; los dos traen los mismos colores y `html.dark` va después. Sin color (null), solo las
     * esquinas si no son las de fábrica.
     *
     * @param  array{light: array<string, array{0: float, 1: float, 2: float}>, dark: array<string, array{0: float, 1: float, 2: float}>}|null  $palette
     */
    public static function css(?array $palette, string $radius = 'soft'): string
    {
        $radiusDecl = $radius !== 'soft' && isset(self::RADII[$radius]) ? '--radius:'.self::RADII[$radius].';' : '';
        if ($palette === null) {
            return $radiusDecl === '' ? '' : 'html:root{'.$radiusDecl.'}';
        }
        $block = function (array $tokens): string {
            $out = '';
            foreach (self::TOKENS as $name) {
                $out .= '--'.$name.':'.self::format($tokens[$name]).';';
            }

            return $out;
        };

        return 'html:root{'.$block($palette['light']).$radiusDecl.'}html.dark{'.$block($palette['dark']).'}';
    }

    /** @param array{0: float, 1: float, 2: float} $p */
    public static function format(array $p): string
    {
        return sprintf('oklch(%s %s %s)', self::num($p[0], 3), self::num($p[1], 3), self::num($p[2], 1));
    }

    /**
     * Mueve la luminosidad en pasos de 0,005 (hacia abajo con -1, hacia arriba con 1) hasta tener el contraste pedido
     * con todas las superficies; el croma baja lo necesario para seguir dentro de sRGB.
     *
     * @param  array{0: float, 1: float, 2: float}  $color
     * @param  list<array{0: float, 1: float, 2: float}>  $against
     * @return array{0: array{0: float, 1: float, 2: float}, 1: bool} el color y si hubo que moverlo
     */
    private static function readable(array $color, array $against, int $direction, float $min = self::TEXT): array
    {
        $p = self::point($color[0], $color[1], $color[2]);
        $moved = false;
        for ($i = 0; $i < 200 && self::minContrast($p, $against) < $min; $i++) {
            $next = round($p[0] + 0.005 * $direction, 3);
            if ($next < 0 || $next > 1) {
                break;
            }
            $p = self::point($next, $color[1], $color[2]);
            $moved = true;
        }

        return [$p, $moved];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $p
     * @param  list<array{0: float, 1: float, 2: float}>  $against
     */
    private static function minContrast(array $p, array $against): float
    {
        $min = INF;
        foreach ($against as $surface) {
            $min = min($min, self::contrast($p, $surface));
        }

        return $min;
    }

    /**
     * El texto de un relleno: el de más contraste entre el casi blanco y el casi negro del tono.
     *
     * @param  array{0: float, 1: float, 2: float}  $fill
     * @param  array{0: float, 1: float, 2: float}  $light
     * @param  array{0: float, 1: float, 2: float}  $dark
     * @return array{0: float, 1: float, 2: float}
     */
    private static function foreground(array $fill, array $light, array $dark): array
    {
        return self::contrast($light, $fill) >= self::contrast($dark, $fill) ? $light : $dark;
    }

    /**
     * Un punto redondeado como va al CSS, con el croma recortado a lo que cabe en sRGB.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    public static function point(float $l, float $c, float $h): array
    {
        $l = round(min(1.0, max(0.0, $l)), 3);
        $h = round(fmod(fmod($h, 360) + 360, 360), 1);
        $c = max(0.0, $c);
        if (! self::inGamut($l, $c, $h)) {
            [$lo, $hi] = [0.0, $c];
            for ($i = 0; $i < 24; $i++) {
                $mid = ($lo + $hi) / 2;
                if (self::inGamut($l, $mid, $h)) {
                    $lo = $mid;
                } else {
                    $hi = $mid;
                }
            }
            $c = $lo;
        }

        return [$l, floor($c * 1000) / 1000, $h];
    }

    /** @return array{0: float, 1: float, 2: float} OKLCH de un #RRGGBB */
    public static function hexToOklch(string $hex): array
    {
        $hex = ltrim($hex, '#');
        $rgb = [];
        foreach ([0, 2, 4] as $i) {
            $v = hexdec(substr($hex, $i, 2)) / 255;
            $rgb[] = $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }
        [$r, $g, $b] = $rgb;
        $l = self::cbrt(0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b);
        $m = self::cbrt(0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b);
        $s = self::cbrt(0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b);
        $okL = 0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s;
        $okA = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
        $okB = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;
        $chroma = sqrt($okA * $okA + $okB * $okB);
        $hue = $chroma < 0.0001 ? 0.0 : fmod(rad2deg(atan2($okB, $okA)) + 360, 360);

        return [$okL, $chroma < 0.0001 ? 0.0 : $chroma, $hue];
    }

    public static function oklchToHex(float $l, float $c, float $h): string
    {
        $out = '#';
        foreach (self::linear($l, $c, $h) as $x) {
            $x = min(1.0, max(0.0, $x));
            $v = $x <= 0.0031308 ? 12.92 * $x : 1.055 * $x ** (1 / 2.4) - 0.055;
            $out .= str_pad(dechex((int) round(min(1.0, max(0.0, $v)) * 255)), 2, '0', STR_PAD_LEFT);
        }

        return strtoupper($out);
    }

    /** @param array{0: float, 1: float, 2: float} $p */
    public static function luminance(array $p): float
    {
        [$r, $g, $b] = array_map(fn (float $x): float => min(1.0, max(0.0, $x)), self::linear($p[0], $p[1], $p[2]));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $x
     * @param  array{0: float, 1: float, 2: float}  $y
     */
    public static function contrast(array $x, array $y): float
    {
        [$a, $b] = [self::luminance($x), self::luminance($y)];

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /** @return array{0: float, 1: float, 2: float} sRGB lineal */
    private static function linear(float $l, float $c, float $h): array
    {
        $rad = deg2rad($h);
        $a = $c * cos($rad);
        $b = $c * sin($rad);
        $l3 = ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m3 = ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s3 = ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return [
            4.0767416621 * $l3 - 3.3077115913 * $m3 + 0.2309699292 * $s3,
            -1.2684380046 * $l3 + 2.6097574011 * $m3 - 0.3413193965 * $s3,
            -0.0041960863 * $l3 - 0.7034186147 * $m3 + 1.7076147010 * $s3,
        ];
    }

    private static function inGamut(float $l, float $c, float $h): bool
    {
        foreach (self::linear($l, $c, $h) as $x) {
            if ($x < -0.0001 || $x > 1.0001) {
                return false;
            }
        }

        return true;
    }

    private static function cbrt(float $x): float
    {
        return $x < 0 ? -((-$x) ** (1 / 3)) : $x ** (1 / 3);
    }

    private static function num(float $v, int $decimals): string
    {
        $s = rtrim(rtrim(number_format($v, $decimals, '.', ''), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }
}
