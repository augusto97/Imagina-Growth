<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use SimpleXMLElement;
use Throwable;

/**
 * «Importar de mi web»: las páginas del sitio conectado según su sitemap (el de WordPress, `wp-sitemap.xml`, o el de
 * Yoast y Rank Math, `sitemap_index.xml`; si no, `sitemap.xml`). Primero las páginas, luego entradas, productos y otros
 * tipos; nunca autores, etiquetas ni categorías. Solo del mismo dominio y sin archivos (PDF, imágenes).
 */
final class SitemapReader
{
    private const CANDIDATES = ['/wp-sitemap.xml', '/sitemap_index.xml', '/sitemap.xml'];

    private const MAX_CHILD_SITEMAPS = 6;

    public function __construct(private readonly WebFetcher $fetcher) {}

    /** @return list<array{url: string, title: string}> */
    public function pages(string $siteUrl, int $limit = 200): array
    {
        $parts = parse_url(trim($siteUrl)) ?: [];
        if (! isset($parts['host'])) {
            throw new KnowledgeFailure('invalid_url');
        }
        $origin = ($parts['scheme'] ?? 'https').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $host = self::bareHost((string) $parts['host']);
        $lastFailure = null;
        foreach (self::CANDIDATES as $path) {
            try {
                $xml = $this->load($origin.$path);
            } catch (KnowledgeFailure $e) {
                $lastFailure = $e;

                continue;
            }
            if ($xml === null) {
                continue;
            }
            $children = self::locs($xml, 'sitemap');
            $urls = $children === [] ? self::locs($xml, 'url') : $this->fromIndex($children);
            $pages = self::pick($urls, $host, $limit);
            if ($pages !== []) {
                return $pages;
            }
        }
        if ($lastFailure !== null && $lastFailure->reason === 'unsafe_url') {
            throw $lastFailure;
        }

        return [];
    }

    /**
     * @param  list<string>  $children
     * @return list<string>
     */
    private function fromIndex(array $children): array
    {
        $children = array_values(array_filter($children, fn (string $u) => preg_match('/(user|author|taxonom|categor|tag|attachment|image|video)/i', $u) !== 1));
        usort($children, fn (string $a, string $b) => self::rank($a) <=> self::rank($b));
        $urls = [];
        foreach (array_slice($children, 0, self::MAX_CHILD_SITEMAPS) as $child) {
            try {
                $xml = $this->load($child);
            } catch (KnowledgeFailure) {
                continue;
            }
            if ($xml !== null) {
                array_push($urls, ...self::locs($xml, 'url'));
            }
        }

        return $urls;
    }

    private static function rank(string $url): int
    {
        return match (true) {
            (bool) preg_match('/page/i', $url) => 0,
            (bool) preg_match('/(service|servicio|product|producto)/i', $url) => 1,
            (bool) preg_match('/post/i', $url) => 2,
            default => 3,
        };
    }

    private function load(string $url): ?SimpleXMLElement
    {
        $body = $this->fetcher->get($url, 'application/xml,text/xml')['body'];
        if (stripos($body, '<!DOCTYPE') !== false) {
            return null; // un sitemap no trae DOCTYPE; si lo trae, es una página o algo raro: no se lee
        }
        try {
            $previous = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        } catch (Throwable) {
            return null;
        }

        return $xml instanceof SimpleXMLElement ? $xml : null;
    }

    /** @return list<string> */
    private static function locs(SimpleXMLElement $xml, string $parent): array
    {
        $out = [];
        foreach ($xml->xpath("//*[local-name()='{$parent}']/*[local-name()='loc']") ?: [] as $loc) {
            $value = trim((string) $loc);
            if ($value !== '') {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $urls
     * @return list<array{url: string, title: string}>
     */
    private static function pick(array $urls, string $host, int $limit): array
    {
        $out = [];
        foreach ($urls as $url) {
            $p = parse_url($url) ?: [];
            if (! isset($p['host']) || self::bareHost((string) $p['host']) !== $host || ! in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
                continue;
            }
            if (preg_match('/\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|mp4|mp3)$/i', (string) ($p['path'] ?? '')) === 1 || isset($out[$url])) {
                continue;
            }
            $out[$url] = ['url' => $url, 'title' => self::titleFromPath((string) ($p['path'] ?? '/'))];
            if (count($out) >= $limit) {
                break;
            }
        }

        return array_values($out);
    }

    public static function titleFromPath(string $path): string
    {
        $segment = trim((string) strrchr('/'.trim($path, '/'), '/'), '/');
        if ($segment === '') {
            return __('Inicio');
        }
        $words = trim((string) preg_replace('/[-_]+/', ' ', rawurldecode($segment)));

        return mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);
    }

    private static function bareHost(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower($host));
    }
}
