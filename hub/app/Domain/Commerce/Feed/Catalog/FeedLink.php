<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

use App\Domain\Sites\Models\Site;

/**
 * El enlace de un producto (0.95.0): sin las marcas de anuncios que trae el archivo (el que mandamos lleva las nuestras, para saber qué venta salió
 * del chat) y con el dominio de la tienda, porque el archivo suele traer el que da la plataforma.
 */
final class FeedLink
{
    private const MAX = 2048;

    private const ADS = '/^(?:utm_.*|_?igr.*|gclid|gbraid|wbraid|dclid|fbclid|ttclid|li_fat_id|msclkid|srsltid|mc_[a-z]+|_ga|_gl)$/i';

    /** Los dominios que da la plataforma, donde la misma página tiene la misma ruta que en el propio. */
    private const PLATFORM = '/\.(?:myshopify\.com|mitiendanube\.com|lojavirtualnuvem\.com\.br|webflow\.io)$/i';

    /** @var list<string> sin «www.» */
    private readonly array $own;

    private readonly string $base;

    public function __construct(Site $site)
    {
        $this->own = array_values(array_unique(array_map(self::bare(...), array_filter([$site->host, ...($site->domains ?? [])]))));
        $this->base = preg_match('#^https?://[^/?\#]+#i', $site->url, $m) === 1 ? $m[0] : 'https://'.$site->host;
    }

    public function clean(?string $raw): ?string
    {
        $url = self::absolute(trim((string) $raw), $this->base);
        if ($url === null) {
            return null;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (preg_match(self::PLATFORM, $host) === 1 && ! $this->owns($host)) {
            $url = $this->base.preg_replace('#^https?://[^/?\#]+#i', '', $url);
        }
        [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$url, $query] = array_pad(explode('?', (string) $url, 2), 2, '');
        $query = implode('&', array_filter(explode('&', (string) $query), fn (string $pair): bool => $pair !== '' && preg_match(self::ADS, rawurldecode(explode('=', $pair, 2)[0])) !== 1));

        return $url.($query !== '' ? '?'.$query : '').($fragment !== null && $fragment !== '' ? '#'.$fragment : '');
    }

    /** El del producto, sin decir cuál talla. */
    public static function withoutVariant(?string $url): ?string
    {
        return $url === null ? null : (string) preg_replace(['/([?&])variant=[^&#]*&?/i', '/[?&](?=#|$)/'], ['$1', ''], $url);
    }

    public static function image(?string $raw): ?string
    {
        return self::absolute(trim((string) $raw), null);
    }

    public function owns(string $host): bool
    {
        return in_array(self::bare($host), $this->own, true);
    }

    private static function absolute(string $url, ?string $base): ?string
    {
        $url = match (true) {
            str_starts_with($url, '//') => 'https:'.$url,
            $base !== null && str_starts_with($url, '/') => $base.$url,
            default => $url,
        };
        $url = str_replace(' ', '%20', $url);

        return strlen($url) <= self::MAX && preg_match('#^https?://[^/?\#\s]+\.[^/?\#\s]+#i', $url) === 1 && preg_match('/[\s<>"\\\\]/', $url) !== 1 && filter_var((string) parse_url($url, PHP_URL_HOST), FILTER_VALIDATE_IP) === false ? $url : null;
    }

    private static function bare(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower($host));
    }
}
