<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Source;

use App\Domain\Sites\Models\Site;

/** El enlace del archivo de productos (0.95.0). Puede traer una clave, así que a la pantalla y al historial solo va recortado. */
final class FeedUrl
{
    /** El de todas las colecciones de una tienda de Shopify: la plataforma lo trae sin instalar nada. */
    public static function shopify(Site $site): string
    {
        return (preg_match('#^https?://[^/?\#]+#i', $site->url, $m) === 1 ? $m[0] : 'https://'.$site->host).'/collections/all.atom';
    }

    /** Lo que alguien pegó, listo para abrirlo: sin espacios y con «https://» si le faltaba. Null si eso no es una dirección. */
    public static function typed(string $text): ?string
    {
        $text = trim($text, " \t\n\r\0\x0B<>\"'");
        $url = preg_match('#^[a-z][a-z0-9+.-]*://#i', $text) === 1 ? $text : 'https://'.$text;
        $host = parse_url(self::split($url)[0], PHP_URL_HOST);

        return preg_match('#^https?://\S+$#i', $url) === 1 && is_string($host) && str_contains(trim($host, '.'), '.') ? $url : null;
    }

    /** «mitienda.com/feeds/google.xml?…»: sin usuario, sin lo que va después de `?` y sin las partes que parecen una clave. */
    public static function short(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return '…';
        }
        $path = implode('/', array_map(function (string $part): string {
            $ext = preg_match('/\.[a-z]{2,5}(?:\.gz)?$/i', $part, $m) === 1 ? $m[0] : '';
            $name = substr($part, 0, strlen($part) - strlen($ext));

            return strlen($name) >= 16 && preg_match('/\d/', $name) === 1 ? '…'.$ext : $part;
        }, explode('/', $parts['path'] ?? '')));

        return mb_strimwidth(preg_replace('/^www\./', '', strtolower($parts['host'])).rtrim($path, '/'), 0, 120, '…').(($parts['query'] ?? '') !== '' ? '?…' : '');
    }

    /** @return array{0: string, 1: array{0: string, 1: string}|null} la dirección sin usuario ni contraseña, y ellos aparte */
    public static function split(string $url): array
    {
        if (preg_match('#^(https?://)([^/?\#@]*)@(.+)$#i', $url, $m) !== 1) {
            return [$url, null];
        }
        [$user, $pass] = array_pad(explode(':', $m[2], 2), 2, '');

        return [$m[1].$m[3], [rawurldecode($user), rawurldecode($pass)]];
    }

    public static function page(string $url, int $page): string
    {
        $url = (string) preg_replace(['/#.*$/s', '/([?&])page=[^&]*&?/', '/[?&]$/'], ['', '$1', ''], $url);

        return $url.(str_contains($url, '?') ? '&' : '?').'page='.$page;
    }
}
