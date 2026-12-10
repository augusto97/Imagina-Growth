<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

/**
 * El ícono que se genera cuando no se subió uno: la marca de fábrica (la línea que sube) en el color de la marca o, si
 * la plataforma o la agencia tienen otro nombre, su inicial. Es un SVG chico que depende solo de la URL
 * (`/marca/auto.svg?c=RRGGBB&l=A`), así que se guarda en caché para siempre. El texto encima va blanco o casi negro,
 * el de más contraste.
 */
final class BrandMark
{
    public static function autoUrl(string $color, ?string $name = null): string
    {
        $query = ['c' => strtoupper(ltrim($color, '#'))];
        if ($name !== null && ($initial = self::initial($name)) !== null) {
            $query['l'] = $initial;
        }

        return '/marca/auto.svg?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** La primera letra o cifra del nombre, en mayúscula (null si no tiene). */
    public static function initial(string $name): ?string
    {
        if (preg_match('/[\p{L}\p{N}]/u', $name, $m) !== 1) {
            return null;
        }

        return mb_strtoupper($m[0]);
    }

    /** Si `l` de la URL es una sola letra o cifra (lo demás no se pinta). */
    public static function validInitial(string $letter): bool
    {
        return preg_match('/^[\p{L}\p{N}]$/u', $letter) === 1;
    }

    public static function svg(string $color, ?string $initial = null): string
    {
        $hex = '#'.strtoupper(ltrim($color, '#'));
        $fg = self::foreground($hex);
        $tile = '<rect width="32" height="32" rx="8" fill="'.$hex.'"/>';
        $inner = $initial !== null && self::validInitial($initial)
            ? '<text x="16" y="21.6" text-anchor="middle" font-family="Inter,ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,sans-serif" font-size="17" font-weight="600" fill="'.$fg.'">'.htmlspecialchars($initial, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</text>'
            : '<path d="M9 21.5 14 15l4 3.5 5-7.5" fill="none" stroke="'.$fg.'" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/><circle cx="23" cy="11" r="2" fill="'.$fg.'"/>';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" width="32" height="32">'.$tile.$inner.'</svg>';
    }

    /** Blanco o casi negro sobre el color, el de más contraste. */
    public static function foreground(string $hex): string
    {
        $color = BrandPalette::hexToOklch($hex);
        $white = BrandPalette::contrast($color, [1.0, 0.0, 0.0]);
        $dark = BrandPalette::contrast($color, [0.17, 0.0, 0.0]);

        return $white >= $dark ? '#FFFFFF' : '#16161D';
    }
}
