<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

/**
 * Con qué está hecha una web, por su portada y sus cabeceras (0.95.0, docs/diseno/en-cualquier-web.md §2.1). Las pistas fuertes son lo que pone la
 * plataforma misma; una débil (una imagen guardada allá, un botón de compra ajeno) no alcanza sola. Se mira el código y nunca lo que dice el texto:
 * un blog que habla de Shopify no es una tienda de Shopify. Si dos empatan o no hay pistas, null: la persona la elige de una lista.
 */
final class RecognizeWeb
{
    private const STRONG = 2;

    private const WEAK = 1;

    /** Lo que alcanza para decirlo. */
    private const ENOUGH = 2;

    private const MAX_BYTES = 1_500_000;

    /** Dónde se busca cada pista: las etiquetas, los scripts de la página o los comentarios. */
    private const CLUES = [
        'shopify' => [
            ['scripts', '~\bShopify\.shop\s*=\s*["\']~', self::STRONG],
            ['scripts', '~\bShopify\.theme\s*=\s*\{~', self::STRONG],
            ['tags', '~<meta[^>]+shopify-(?:digital-wallet|checkout-api-token)~i', self::STRONG],
            ['tags', '~\bid=["\']shopify-section-~i', self::STRONG],
            ['tags', '~(?:src|href)=["\'][^"\']*//cdn\.shopify\.com/~i', self::WEAK],
        ],
        'tiendanube' => [
            ['scripts', '~\bLS\.store\s*=\s*\{~', self::STRONG],
            ['tags', '~(?:src|href)=["\'][^"\']*\.(?:mitiendanube|lojavirtualnuvem)\.com(?:\.br)?/stores/[^"\']*/themes/~i', self::STRONG],
            ['tags', '~(?:src|href)=["\'][^"\']*\.(?:mitiendanube|lojavirtualnuvem)\.com(?:\.br)?/~i', self::WEAK],
        ],
        'wix' => [
            ['tags', '~<meta[^>]+content=["\']Wix\.com Website Builder~i', self::STRONG],
            ['tags', '~\bid=["\']wix-(?:essential-viewer-model|viewer-model|warmup-data|fedops)["\']~i', self::STRONG],
            ['tags', '~(?:src|href)=["\']https?://static\.parastorage\.com/services/~i', self::STRONG],
            ['tags', '~(?:src|href)=["\']https?://static\.wixstatic\.com/~i', self::WEAK],
        ],
        'webflow' => [
            ['tags', '~<html[^>]+\bdata-wf-(?:site|page)=~i', self::STRONG],
            ['tags', '~<meta[^>]+content=["\']Webflow["\']~i', self::STRONG],
            ['tags', '~(?:src|href)=["\'][^"\']*\.website-files\.com/~i', self::WEAK],
        ],
        'squarespace' => [
            ['comments', '~This is Squarespace\.~i', self::STRONG],
            ['scripts', '~\bStatic\.SQUARESPACE_CONTEXT\s*=~', self::STRONG],
            ['tags', '~(?:src|href)=["\'][^"\']*//images\.squarespace-cdn\.com/~i', self::WEAK],
        ],
        'wordpress' => [
            ['tags', '~<link[^>]+https://api\.w\.org/~i', self::STRONG],
            ['tags', '~<meta[^>]+content=["\'](?:WordPress|WooCommerce) \d~i', self::STRONG],
            ['tags', '~(?:src|href)=["\'][^"\']*/wp-(?:includes/|content/(?:themes|plugins)/)~i', self::STRONG],
            ['tags', '~(?:src|href)=["\'][^"\']*/wp-content/uploads/~i', self::WEAK],
        ],
    ];

    /** Lo que solo pone WooCommerce, en una página que ya se sabe de WordPress. */
    private const WOOCOMMERCE = [
        ['tags', '~(?:src|href)=["\'][^"\']*/plugins/woocommerce/~i'],
        ['tags', '~<meta[^>]+content=["\']WooCommerce \d~i'],
        ['tags', '~<body[^>]+\bwoocommerce(?:-page|-no-js|-js|["\'\s])~i'],
        ['scripts', '~\b(?:wc_add_to_cart_params|woocommerce_params)\s*=~'],
    ];

    /**
     * @param  array<string, string>  $headers  en minúsculas
     * @return string|null `woocommerce`, `wordpress` o una de `SiteCapabilities::SCRIPT_PLATFORMS`; null si no se sabe
     */
    public static function in(string $html, array $headers): ?string
    {
        $page = self::parts($html);
        $points = self::fromHeaders($headers);
        foreach (self::CLUES as $platform => $clues) {
            foreach ($clues as [$where, $pattern, $weight]) {
                if (preg_match($pattern, $page[$where]) === 1) {
                    $points[$platform] = ($points[$platform] ?? 0) + $weight;
                }
            }
        }
        arsort($points);
        $platform = array_key_first($points);
        $scores = array_values($points);
        if ($platform === null || $scores[0] < self::ENOUGH || ($scores[1] ?? 0) === $scores[0]) {
            return null;
        }
        if ($platform !== 'wordpress') {
            return $platform;
        }
        foreach (self::WOOCOMMERCE as [$where, $pattern]) {
            if (preg_match($pattern, $page[$where]) === 1) {
                return 'woocommerce';
            }
        }

        return 'wordpress';
    }

    /** ¿Lo que se ve es la puerta de una tienda que todavía no abre? */
    public static function asksPassword(string $html): bool
    {
        $tags = self::parts($html)['tags'];

        return preg_match('~<form[^>]+(?:storefront-password-form|action=["\'][^"\']*/password["\'])~i', $tags) === 1
            || preg_match('~<body[^>]+\btemplate-password\b~i', $tags) === 1;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, int>
     */
    private static function fromHeaders(array $headers): array
    {
        $points = [];
        // Una tienda de Shopify con su propia página por fuera (Hydrogen) no tiene un tema donde pegar el código.
        $powered = strtolower($headers['powered-by'] ?? '');
        if (($powered === 'shopify' || isset($headers['x-shopid'])) && ! str_contains($powered, 'hydrogen')) {
            $points['shopify'] = self::STRONG;
        }
        if (isset($headers['x-wix-request-id'])) {
            $points['wix'] = self::STRONG;
        }
        if (strtolower($headers['server'] ?? '') === 'squarespace') {
            $points['squarespace'] = self::STRONG;
        }
        if (str_contains($headers['link'] ?? '', 'https://api.w.org/')) {
            $points['wordpress'] = self::STRONG;
        }

        return $points;
    }

    /**
     * La página en tres: lo que hay en sus etiquetas, en sus scripts y en sus comentarios. El texto queda por fuera.
     *
     * @return array{tags: string, scripts: string, comments: string}
     */
    public static function parts(string $html): array
    {
        $html = substr($html, 0, self::MAX_BYTES);
        $comments = preg_match_all('~<!--(.*?)-->~s', $html, $c) > 0 ? implode("\n", $c[1]) : '';
        $scripts = preg_match_all('~<script\b[^>]*>(.*?)</script~is', $html, $s) > 0 ? implode("\n", $s[1]) : '';
        $rest = (string) preg_replace(['~<!--.*?-->~s', '~(<script\b[^>]*>).*?</script~is'], ['', '$1</script'], $html);
        $tags = preg_match_all('~<[a-z][^<>]*>~i', $rest, $t) > 0 ? implode("\n", $t[0]) : '';

        return ['tags' => $tags, 'scripts' => $scripts, 'comments' => $comments];
    }
}
