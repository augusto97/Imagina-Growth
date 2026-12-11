<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Knowledge\Support\WebFetcher;
use App\Domain\Onsite\Support\ReadableColor;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lee la marca en el HTML de la portada (kit de marca, 0.30.0), sin efectos: el color principal, la paleta y los
 * logos posibles en orden de confianza. Lo usa `DetectBrandKit`, que baja la página, las hojas de estilo y el logo.
 *
 * - **Color:** las variables de los temas y constructores más usados en LATAM (las mismas de `SITE_VARS` del paquete de
 *   widgets del tracker: Elementor, Astra, Kadence, Blocksy, WoodMart, el `theme.json` de WordPress), luego
 *   `<meta name="theme-color">` y por último el color con tinte que más se repite en los estilos. Nunca uno casi
 *   blanco; uno gris o negro solo si viene de una variable o del `theme-color` (una marca puede ser negra).
 * - **Logo:** el logo propio de WordPress (`img.custom-logo`), el del constructor (`.site-logo`, Elementor), una imagen
 *   que dice «logo» en su clase, nombre, `alt` o dirección, el `logo` de los datos estructurados (JSON-LD), el ícono
 *   de la app (`apple-touch-icon` o un ícono de 96 px o más) y, solo como sugerencia, la imagen para compartir
 *   (`og:image`, casi siempre una foto).
 */
final class BrandDetector
{
    /** Las mismas variables que `tracker/widgets/lib/color.ts` (`SITE_VARS`), en el mismo orden. */
    public const SITE_VARS = ['--e-global-color-primary', '--ast-global-color-0', '--global-palette1', '--theme-palette-color-1',
        '--wd-primary-color', '--primary-color', '--wp--preset--color--primary', '--wp--preset--color--accent', '--accent'];

    /** Los logos que se aplican solos; `og_image` solo se sugiere. */
    public const TRUSTED_SOURCES = ['custom_logo', 'site_logo', 'named', 'schema', 'icon'];

    public const MAX_CSS_BYTES = 600_000;

    /**
     * @return array{theme_color: string|null, css: string, stylesheets: list<string>, logos: list<array{url: string, source: string}>}
     */
    public static function fromHtml(string $html, string $baseUrl): array
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xp = new DOMXPath($dom);

        $theme = null;
        foreach ($xp->query('//meta[@name="theme-color" or @name="msapplication-TileColor"]') ?: [] as $meta) {
            if ($meta instanceof DOMElement && ($hex = self::toHex($meta->getAttribute('content'))) !== null) {
                $theme = $hex;
                break;
            }
        }

        $css = '';
        foreach ($xp->query('//style') ?: [] as $style) {
            if (! $style instanceof DOMElement) {
                continue;
            }
            $css .= "\n".$style->textContent;
            if (strlen($css) > self::MAX_CSS_BYTES) {
                break;
            }
        }

        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        $sheets = [];
        foreach ($xp->query('//link[contains(@rel,"stylesheet")]') ?: [] as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            $href = self::absolute(trim($link->getAttribute('href')), $baseUrl);
            // Solo las del mismo sitio que suelen traer los colores globales (el kit de Elementor, los estilos del tema).
            if ($href !== null && strtolower((string) parse_url($href, PHP_URL_HOST)) === ltrim($host, '.')
                && preg_match('#elementor/css/post-\d+\.css|global|custom|theme|style\.css|kadence|astra|blocksy#i', $href) === 1) {
                $sheets[] = $href;
            }
        }

        return ['theme_color' => $theme, 'css' => substr($css, 0, self::MAX_CSS_BYTES), 'stylesheets' => array_values(array_unique(array_slice($sheets, 0, 3))), 'logos' => self::logos($xp, $baseUrl)];
    }

    /**
     * El color principal y la paleta con lo que se leyó.
     *
     * @return array{color: string|null, colors: list<string>}
     */
    public static function pickColors(?string $themeColor, string $css): array
    {
        $vars = [];
        if (preg_match_all('/(--[a-z0-9_-]+)\s*:\s*(#[0-9a-f]{3,8}\b|rgba?\([^)]*\))/i', $css, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                $name = strtolower($match[1]);
                if (! isset($vars[$name]) && ($hex = self::toHex($match[2])) !== null) {
                    $vars[$name] = $hex;
                }
            }
        }
        $counts = [];
        if (preg_match_all('/(?:background-color|background|[^-]color|border-color|fill)\s*:\s*(#[0-9a-f]{3,6})\b/i', $css, $m) > 0) {
            foreach ($m[1] as $value) {
                $hex = self::toHex($value);
                if ($hex !== null && self::chromatic($hex) && ! self::nearWhite($hex)) {
                    $counts[$hex] = ($counts[$hex] ?? 0) + 1;
                }
            }
        }
        arsort($counts);

        $ordered = [];
        foreach (self::SITE_VARS as $name) {
            if (isset($vars[$name])) {
                $ordered[] = $vars[$name];
            }
        }
        if ($themeColor !== null) {
            $ordered[] = $themeColor;
        }
        $usable = array_values(array_filter($ordered, fn (string $hex) => ! self::nearWhite($hex)));
        $chroma = array_values(array_filter($usable, fn (string $hex) => self::chromatic($hex)));
        $frequent = array_keys(array_filter($counts, fn (int $n) => $n >= 2));
        $main = $chroma[0] ?? $usable[0] ?? $frequent[0] ?? null;

        $palette = [];
        foreach (array_merge($main !== null ? [$main] : [], $chroma, $frequent) as $hex) {
            if (! in_array($hex, $palette, true)) {
                $palette[] = $hex;
            }
        }

        return ['color' => $main, 'colors' => array_slice($palette, 0, 6)];
    }

    /** `#RGB`, `#RRGGBB`, `#RRGGBBAA` o `rgb()`/`rgba()` → `#RRGGBB` en mayúsculas (null si no se entiende o es transparente). */
    public static function toHex(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value, $m) === 1) {
            $h = $m[1];
            if (strlen($h) === 3) {
                $h = $h[0].$h[0].$h[1].$h[1].$h[2].$h[2];
            }
            if (strlen($h) === 8) {
                if (hexdec(substr($h, 6, 2)) < 200) {
                    return null;
                }
                $h = substr($h, 0, 6);
            }

            return '#'.strtoupper($h);
        }
        if (preg_match('/^rgba?\(\s*(\d{1,3})[\s,]+(\d{1,3})[\s,]+(\d{1,3})\s*(?:[,\/]\s*([\d.]+%?))?\s*\)$/', $value, $m) === 1) {
            if (isset($m[4]) && (str_ends_with($m[4], '%') ? (float) $m[4] / 100 : (float) $m[4]) < 0.8) {
                return null;
            }

            return sprintf('#%02X%02X%02X', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }

        return null;
    }

    /** Casi blanco (como el tracker: luminancia de 0,8 o más): no sirve de color de marca. */
    public static function nearWhite(string $hex): bool
    {
        return (ReadableColor::luminance($hex) ?? 1.0) >= 0.8;
    }

    /** Con tinte (no gris, blanco ni negro). */
    public static function chromatic(string $hex): bool
    {
        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        return max($r, $g, $b) - min($r, $g, $b) >= 40;
    }

    /** @return list<array{url: string, source: string}> */
    private static function logos(DOMXPath $xp, string $base): array
    {
        $out = [];
        $add = function (?string $url, string $source) use (&$out): void {
            if ($url !== null && count($out) < 8 && ! in_array($url, array_column($out, 'url'), true)) {
                $out[] = ['url' => $url, 'source' => $source];
            }
        };
        $lower = "translate(%s,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')";
        $queries = [
            'custom_logo' => '//img[contains(concat(" ", normalize-space(@class), " "), " custom-logo ")]',
            'site_logo' => '//*[contains(@class,"site-logo") or contains(@class,"theme-site-logo") or contains(@class,"custom-logo-link")]//img',
            'named' => '//img[contains('.sprintf($lower, '@class').',"logo") or contains('.sprintf($lower, '@id').',"logo") or contains('.sprintf($lower, '@alt').',"logo") or contains('.sprintf($lower, '@src').',"logo")]',
        ];
        foreach ($queries as $source => $query) {
            foreach ($xp->query($query) ?: [] as $img) {
                if ($img instanceof DOMElement) {
                    $add(self::imageUrl($img, $base), $source);
                }
            }
        }
        foreach ($xp->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            if (! $script instanceof DOMElement) {
                continue;
            }
            $data = json_decode($script->textContent, true);
            if (is_array($data)) {
                $add(self::absolute((string) (self::schemaLogo($data) ?? ''), $base), 'schema');
            }
        }
        foreach ($xp->query('//link[@rel="apple-touch-icon" or @rel="apple-touch-icon-precomposed" or contains(@rel,"icon")]') ?: [] as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            $sizes = (int) explode('x', strtolower($link->getAttribute('sizes')).'x')[0];
            if (str_contains($link->getAttribute('rel'), 'apple-touch-icon') || $sizes >= 96) {
                $add(self::absolute(trim($link->getAttribute('href')), $base), 'icon');
            }
        }
        foreach ($xp->query('//meta[@property="og:image"]') ?: [] as $meta) {
            if ($meta instanceof DOMElement) {
                $add(self::absolute(trim($meta->getAttribute('content')), $base), 'og_image');
            }
        }

        return $out;
    }

    private static function imageUrl(DOMElement $img, string $base): ?string
    {
        foreach (['src', 'data-src', 'data-lazy-src', 'data-orig-src'] as $attr) {
            $url = self::absolute(trim($img->getAttribute($attr)), $base);
            if ($url !== null) {
                return $url;
            }
        }
        $srcset = trim($img->getAttribute('srcset'));

        return $srcset !== '' ? self::absolute(trim(explode(' ', $srcset)[0]), $base) : null;
    }

    /** @param  array<mixed>  $data */
    private static function schemaLogo(array $data, int $depth = 0): ?string
    {
        if ($depth > 6) {
            return null;
        }
        $logo = $data['logo'] ?? null;
        if (is_string($logo) && $logo !== '') {
            return $logo;
        }
        if (is_array($logo) && is_string($logo['url'] ?? null)) {
            return $logo['url'];
        }
        foreach ($data as $value) {
            if (is_array($value) && ($found = self::schemaLogo($value, $depth + 1)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** Una dirección absoluta http(s) o null (sin `data:` ni `javascript:`). */
    public static function absolute(string $url, string $base): ?string
    {
        if ($url === '' || preg_match('#^(data|javascript|blob):#i', $url) === 1) {
            return null;
        }
        $abs = WebFetcher::resolve($base, html_entity_decode($url, ENT_QUOTES | ENT_HTML5));

        return preg_match('#^https?://[^\s]+$#i', $abs) === 1 ? mb_substr($abs, 0, 1000) : null;
    }
}
