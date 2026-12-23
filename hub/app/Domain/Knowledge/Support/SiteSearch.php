<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Support\Net\IpAddress;

/**
 * Busca las páginas de un sitio (0.85.0) en este orden:
 *
 * 1. la dirección que escribió la persona, si es la de un mapa;
 * 2. los mapas que nombra su `robots.txt` (Rank Math, Yoast y WordPress lo escriben solos): sirve también con otro nombre;
 * 3. los nombres de siempre, en la carpeta del sitio y en la raíz del dominio;
 * 4. la lista de páginas de WordPress (`wp/v2/pages`): sin mapa, con el mapa apagado o si tarda demasiado.
 *
 * Una búsqueda por objeto. Anota qué pasó en cada dirección y no pasa de `SECONDS` en total: alguien está mirando la pantalla.
 *
 * @phpstan-import-type Attempt from SitePages
 */
final class SiteSearch
{
    /** Rank Math y Yoast, WordPress, los demás y SEOPress. */
    private const NAMES = ['sitemap_index.xml', 'wp-sitemap.xml', 'sitemap.xml', 'sitemaps.xml'];

    private const MAX_CHILDREN = 6;

    private const MAX_DEPTH = 2;

    /** Un `robots.txt` o un índice pueden nombrar miles de mapas. */
    private const MAX_REQUESTS = 25;

    /** El primer mapa de una tienda grande se arma en ese momento y tarda; el siguiente sale rápido. */
    private const REQUEST_SECONDS = 15;

    private const ROBOTS_SECONDS = 8;

    private const SECONDS = 35;

    /** De los archivos de un índice, los que no llevan a páginas que digan algo del negocio. */
    private const LISTINGS = ['user', 'users', 'author', 'authors', 'taxonomies', 'taxonomy', 'category', 'categories', 'categoria', 'categorias', 'cat', 'tag', 'tags',
        'etiqueta', 'etiquetas', 'brand', 'format', 'attachment', 'attachments', 'image', 'images', 'video', 'videos', 'news', 'locations'];

    /** @var list<Attempt> */
    private array $tried = [];

    /** @var list<string> los dominios del sitio: el que se pidió y al que redirige, si se mudó */
    private array $hosts;

    private readonly float $until;

    private readonly string $origin;

    /** Un mapa tardó demasiado: insistir con otro solo hace esperar más. La lista de WordPress es más liviana. */
    private bool $slow = false;

    /** El sitio no abre: no se le pide nada más. */
    private bool $down = false;

    private int $requests = 0;

    private ?string $seenFrom = null;

    private readonly ?string $map;

    private readonly string $home;

    public function __construct(private readonly WebFetcher $fetcher, string $address, private readonly int $limit)
    {
        $address = self::normalize($address);
        $parts = parse_url($address) ?: [];
        if (! isset($parts['host'])) {
            throw new KnowledgeFailure('invalid_url');
        }
        $this->origin = strtolower((string) ($parts['scheme'] ?? 'https')).'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = (string) ($parts['path'] ?? '');
        $isMap = preg_match('~\.xml(\.gz)?$~i', $path) === 1 || preg_match('~(^|&)sitemap=~', (string) ($parts['query'] ?? '')) === 1;
        $this->map = $isMap ? $address : null;
        // El mapa va en la carpeta del sitio: `negocio.co/tienda/sitemap_index.xml` es de `negocio.co/tienda`.
        $folder = $isMap ? (string) preg_replace('~/[^/]*$~', '', $path) : rtrim($path, '/');
        $this->home = $this->origin.$folder;
        $this->hosts = [self::bareHost((string) $parts['host'])];
        $this->until = microtime(true) + self::SECONDS;
    }

    /** Lo que escribió la persona, como dirección: `negocio.co` también sirve. */
    public static function normalize(string $address): string
    {
        $address = trim($address);

        return preg_match('~^[a-z][a-z0-9+.-]*://~i', $address) === 1 ? $address : 'https://'.ltrim($address, '/');
    }

    /** ¿Parece la dirección de una web? «mi tienda» no lo es, y un dominio con eñe sí. */
    public static function looksRight(string $address): bool
    {
        $host = (string) parse_url($address, PHP_URL_HOST);

        return preg_match('/^[\p{L}\p{N}][\p{L}\p{N}.-]*\.[\p{L}\p{N}-]+$/u', $host) === 1 || IpAddress::isIp($host);
    }

    public static function bareHost(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower($host));
    }

    /** @param string|null $restUrl la dirección de la API de WordPress que dio el plugin al conectarse */
    public function run(?string $restUrl = null): SitePages
    {
        foreach ($this->maps() as $group) {
            $urls = [];
            foreach ($group as $url) {
                $urls = [...$urls, ...$this->read($url)];
            }
            $pages = $this->pick(array_map(fn (string $url): array => ['url' => $url, 'title' => ''], $urls));
            if ($pages !== []) {
                return $this->result($pages, SitePages::MAP, $group[0]);
            }
            if ($urls !== []) {
                $this->failed($group[0], SitePages::MAP, 'other_domain', null, self::bareHost((string) parse_url($urls[0], PHP_URL_HOST)));
            }
        }
        [$pages, $list] = $this->fromWordPress($restUrl);

        return $this->result($pages, SitePages::WORDPRESS, $list);
    }

    /** @param list<array{url: string, title: string}> $pages */
    private function result(array $pages, string $via, ?string $foundIn): SitePages
    {
        return $pages === []
            ? new SitePages($this->home, [], $this->tried, seenFrom: $this->seenFrom)
            : new SitePages($this->home, $pages, $this->tried, $via, $foundIn, $this->seenFrom, count($pages) >= $this->limit);
    }

    /**
     * Los mapas por probar, en orden y sin repetir. Los de `robots.txt` van juntos: a veces nombra uno por cada tipo de página.
     *
     * @return iterable<list<string>>
     */
    private function maps(): iterable
    {
        $seen = [];
        $new = function (array $urls) use (&$seen): array {
            $urls = array_values(array_diff(array_unique($urls), $seen));
            array_push($seen, ...$urls);

            return $urls;
        };
        $at = fn (string $base): array => array_map(fn (string $name): string => $base.'/'.$name, self::NAMES);
        if ($this->map !== null) {
            yield $new([$this->map]);
        }
        $named = $this->stopped() ? [] : $this->fromRobots();
        // Con el sitio en una carpeta, `robots.txt` puede ser de otro WordPress en la raíz: primero lo suyo.
        $folder = substr($this->home, strlen($this->origin)).'/';
        $own = array_values(array_filter($named, fn (string $url): bool => str_starts_with((string) parse_url($url, PHP_URL_PATH), $folder)));
        foreach ([$own, ...array_map(fn (string $url): array => [$url], $at($this->home)), $named, ...array_map(fn (string $url): array => [$url], $at($this->origin))] as $group) {
            $group = $new($group);
            if ($group !== [] && ! $this->stopped()) {
                yield $group;
            }
        }
    }

    private function stopped(): bool
    {
        return $this->slow || $this->down;
    }

    /** @return list<string> */
    private function fromRobots(): array
    {
        $body = $this->fetch($this->origin.'/robots.txt', 'text/plain', null, self::ROBOTS_SECONDS);
        preg_match_all('~^\s*sitemap\s*:\s*(\S+)~im', (string) $body, $found);

        return self::worthReading(array_values(array_filter($found[1], fn (string $url): bool => preg_match('~^https?://~i', $url) === 1)));
    }

    /**
     * Las direcciones de un mapa o, si es un índice, las de los mapas que nombra.
     *
     * @return list<string>
     */
    private function read(string $url, int $depth = 0): array
    {
        $body = $this->fetch($url, 'application/xml,text/xml', SitePages::MAP);
        if ($body === null) {
            return [];
        }
        $file = SitemapFile::read($body, (int) config('igr-ai.knowledge.web_max_bytes', 3 * 1024 * 1024));
        if ($file === null || ($file->maps === [] && $file->pages === [])) {
            $this->failed($url, SitePages::MAP, $file === null ? 'not_sitemap' : 'empty');

            return [];
        }
        $urls = $file->pages;
        foreach ($depth < self::MAX_DEPTH ? array_slice(self::worthReading($file->maps), 0, self::MAX_CHILDREN) : [] as $child) {
            if ($this->stopped() || count($urls) >= $this->limit) {
                break;
            }
            $urls = [...$urls, ...$this->read($child, $depth + 1)];
        }

        return $urls;
    }

    /**
     * De los mapas de un índice, los que llevan a páginas: primero las páginas, luego lo que se ofrece y las entradas. Se mira solo el
     * nombre del archivo: el dominio puede decir «tag» o «imagen» (`vintage.co`) y eso no lo hace una lista de etiquetas.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    private static function worthReading(array $urls): array
    {
        $rank = [];
        foreach ($urls as $url) {
            $parts = parse_url($url) ?: [];
            $name = strtolower(basename((string) ($parts['path'] ?? '')).' '.($parts['query'] ?? ''));
            if (array_intersect((array) preg_split('/[^a-z]+/', $name), self::LISTINGS) !== []) {
                continue;
            }
            $rank[$url] = match (true) {
                str_contains($name, 'page') || str_contains($name, 'pagina') => 0,
                preg_match('/(service|servicio|product|producto)/', $name) === 1 => 1,
                str_contains($name, 'post') => 2,
                default => 3,
            };
        }
        asort($rank);

        return array_map(strval(...), array_keys($rank));
    }

    /**
     * Las páginas y las entradas publicadas, por la API pública de WordPress.
     *
     * @return array{list<array{url: string, title: string}>, string|null}
     */
    private function fromWordPress(?string $restUrl): array
    {
        $roots = [$this->home.'/wp-json/', $this->home.'/?rest_route=/'];
        if ($restUrl !== null && $this->map === null && preg_match('~^(https?://.*?)imagina-growth/v1~i', $restUrl, $m) === 1) {
            $roots = [$m[1]];
        }
        $this->slow = false;
        foreach ($roots as $root) {
            $pages = $this->stopped() ? null : $this->wordPressList($root, 'pages', '&orderby=menu_order&order=asc');
            if ($pages === null) {
                continue;
            }
            $posts = count($pages) < $this->limit ? $this->wordPressList($root, 'posts') ?? [] : [];

            return [$this->pick([...$pages, ...$posts]), $root];
        }

        return [[], null];
    }

    /** @return list<array{url: string, title: string}>|null null si no respondió como WordPress */
    private function wordPressList(string $root, string $type, string $order = ''): ?array
    {
        $url = $root.'wp/v2/'.$type.(str_contains($root, '?') ? '&' : '?').'per_page=100&_fields=link,title'.$order;
        $body = $this->fetch($url, 'application/json', SitePages::WORDPRESS);
        if ($body === null) {
            return null;
        }
        // Igual que en un mapa: otro plugin puede dejar avisos antes.
        $start = str_ends_with(rtrim($body), '[]') ? strlen(rtrim($body)) - 2 : strpos($body, '[{');
        $rows = $start === false ? null : json_decode(substr($body, $start), true);
        if (! is_array($rows)) {
            $this->failed($url, SitePages::WORDPRESS, 'not_sitemap');

            return null;
        }
        if ($rows === [] && $type === 'pages') {
            $this->failed($url, SitePages::WORDPRESS, 'empty');
        }
        $out = [];
        foreach ($rows as $row) {
            $link = is_array($row) ? ($row['link'] ?? null) : null;
            if (is_string($link) && $link !== '') {
                $title = is_array($row['title'] ?? null) ? $row['title']['rendered'] ?? '' : '';
                $out[] = ['url' => $link, 'title' => trim(html_entity_decode(strip_tags(is_string($title) ? $title : ''), ENT_QUOTES | ENT_HTML5))];
            }
        }

        return $out;
    }

    /**
     * Lo que respondió esa dirección, o null y el motivo anotado.
     *
     * @param  string|null  $kind  null para `robots.txt`: es el archivo más liviano del sitio, así que solo se anota si el sitio no
     *                             abre (que no lo tenga no dice nada)
     */
    private function fetch(string $url, string $accept, ?string $kind, int $seconds = self::REQUEST_SECONDS): ?string
    {
        if (++$this->requests > self::MAX_REQUESTS) {
            return null;
        }
        try {
            $page = $this->fetcher->get($url, $accept, $seconds, $this->until);
        } catch (KnowledgeFailure $e) {
            $this->seenFrom ??= $e->ip;
            $this->slow = $this->slow || $e->reason === 'timeout';
            $this->down = $this->down || in_array($e->reason, ['unreachable', 'unsafe_url'], true) || ($kind === null && $e->reason === 'timeout');
            if ($kind !== null || $this->down) {
                $this->failed($url, $kind ?? SitePages::MAP, self::reason($e), $e->status, $e->firewall);
            }

            return null;
        }
        // El sitio que se mudó redirige al dominio nuevo, y sus páginas son de ese.
        $asked = self::bareHost((string) parse_url($url, PHP_URL_HOST));
        $answered = self::bareHost((string) parse_url($page['url'], PHP_URL_HOST));
        if (in_array($asked, $this->hosts, true) && ! in_array($answered, $this->hosts, true)) {
            $this->hosts[] = $answered;
        }

        return $page['body'];
    }

    private static function reason(KnowledgeFailure $e): string
    {
        return $e->reason !== 'http_error' ? $e->reason : match (true) {
            $e->status === 401 => 'login',
            $e->status === null || $e->status >= 500 => 'server_error',
            default => 'not_found',
        };
    }

    private function failed(string $url, string $kind, string $reason, ?int $status = null, ?string $detail = null): void
    {
        $this->tried[] = ['url' => $url, 'kind' => $kind, 'reason' => $reason, 'status' => $status, 'detail' => $detail];
    }

    /**
     * Las del sitio, sin archivos y sin repetir. Sin título, el que dice la dirección.
     *
     * @param  list<array{url: string, title: string}>  $found
     * @return list<array{url: string, title: string}>
     */
    private function pick(array $found): array
    {
        $out = [];
        foreach ($found as $page) {
            $p = parse_url($page['url']) ?: [];
            if (! isset($p['host']) || ! in_array(self::bareHost((string) $p['host']), $this->hosts, true) || ! in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
                continue;
            }
            $path = (string) ($p['path'] ?? '');
            if (preg_match('/\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|mp4|mp3|kml|xml)$/i', $path) === 1 || isset($out[$page['url']])) {
                continue;
            }
            $out[$page['url']] = ['url' => $page['url'], 'title' => mb_substr($page['title'] !== '' ? $page['title'] : self::titleFromPath($path), 0, 200)];
            if (count($out) >= $this->limit) {
                break;
            }
        }

        return array_values($out);
    }

    private static function titleFromPath(string $path): string
    {
        $segment = trim((string) strrchr('/'.trim($path, '/'), '/'), '/');
        if ($segment === '') {
            return __('Inicio');
        }
        $words = trim((string) preg_replace('/[-_]+/', ' ', rawurldecode($segment)));

        return mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);
    }
}
