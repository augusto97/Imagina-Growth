<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Models\Site;

/**
 * La dirección de una tienda, lista para comparar (0.84.0, docs/api-connector.md §4.3). El plugin la manda en el `User-Agent`
 * de todo lo que firma desde la 0.1.0: `ImaginaGrowthConnector/0.1.30; https://tienda.co` (y, desde la 0.1.30, el entorno de
 * WordPress si no es producción: `…; https://tienda.co; staging`).
 *
 * Es la misma tienda aunque cambien el esquema, `www.`, las mayúsculas, la barra final o el idioma: los plugins de idiomas
 * ponen `/en`, `/pt-br` o `en.tienda.co`. Los códigos que también son un país de la región (`co`, `ar`, `sv`, `ve`, `pa`…) no se
 * toman como idioma: ahí suele haber otra tienda. Otra carpeta, otro subdominio, otro puerto u otro dominio es otra dirección.
 */
final class StoreAddress
{
    private const LANGUAGES = ['es', 'en', 'pt', 'fr', 'de', 'it', 'nl', 'ca', 'eu', 'gl', 'ru', 'uk', 'pl', 'cs', 'ro', 'hu', 'el', 'tr', 'he', 'ja', 'ko', 'zh', 'hi', 'id', 'vi', 'th', 'da', 'fi', 'nb', 'no'];

    /** Partes de una dirección que delatan una copia de prueba. */
    private const TEST_WORDS = ['staging', 'stage', 'stg', 'dev', 'develop', 'development', 'test', 'testing', 'tests', 'prueba', 'pruebas', 'demo', 'copia', 'clon', 'clone', 'sandbox', 'preview', 'temp', 'temporal', 'tmp', 'beta', 'local', 'localhost', 'old', 'new', 'nuevo', 'nueva', 'backup', 'bak', 'respaldo', 'desarrollo', 'qa', 'uat', 'pre', 'preprod', 'borrador', 'maqueta', 'migracion', 'migration'];

    /** Direcciones prestadas de los hostings y de los programas para trabajar en el computador. */
    private const TEST_DOMAINS = ['wpengine.com', 'wpenginepowered.com', 'kinsta.cloud', 'cloudwaysapps.com', 'wpstage.net', 'sg-host.com', 'myftpupload.com', 'hostingersite.com', 'instawp.xyz', 'instawp.link', 'instawp.co', 'tastewp.com', 'tastewp.app', 'pantheonsite.io', 'flywheelsites.com', 'flywheelstaging.com', 'serveravatar.com', 'svrdb.io', 'ddev.site', 'lndo.site', 'wpcomstaging.com', 'mybluehost.me', 'temp.domains', 'dreamhosters.com', 'onrocket.site', 'easywp.com', 'nxcli.io', 'nxcli.net', 'liquidwebsites.com', 'siteground.biz', 'templweb.site', 'rapydapps.cloud', 'plesk.page', 'tempurl.host', 'hstgr.cloud', 'hstgr.io', 'preview-domain.com', 'secureserver.net', 'azurewebsites.net', 'sslip.io', 'nip.io', 'ngrok.io', 'ngrok.app', 'ngrok-free.app', 'trycloudflare.com', 'localwp.com', 'local', 'test', 'localhost', 'example', 'invalid', 'internal'];

    private function __construct(
        public readonly string $host,
        public readonly ?int $port,
        public readonly string $path,
        public readonly string $url,
        public readonly ?string $environment,
    ) {}

    /** La dirección que trae el `User-Agent` del plugin, o null si no la trae (un cortafuegos la quitó o la cambió). */
    public static function fromUserAgent(?string $agent): ?self
    {
        if ($agent === null || preg_match('~^ImaginaGrowthConnector/[\w.\-]+;\s*(https?://[^\s;]+)(?:;\s*([a-z]{3,20}))?~i', $agent, $m) !== 1) {
            return null;
        }

        return self::parse($m[1], isset($m[2]) ? strtolower($m[2]) : null);
    }

    public static function parse(?string $url, ?string $environment = null): ?self
    {
        $parts = is_string($url) ? parse_url(trim($url)) : false;
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? self::host((string) ($parts['host'] ?? '')) : null;
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || $host === null) {
            return null;
        }
        $port = isset($parts['port']) && ! in_array((int) $parts['port'], [80, 443], true) ? (int) $parts['port'] : null;
        $path = strtolower((string) preg_replace('~/+~', '/', '/'.trim((string) ($parts['path'] ?? ''), '/')));
        $path = rtrim((string) preg_replace('~/index\.php$~', '', $path), '/');
        $clean = $scheme.'://'.strtolower((string) ($parts['host'] ?? '')).($port !== null ? ':'.$port : '').rtrim((string) preg_replace('~/+~', '/', (string) ($parts['path'] ?? '')), '/');
        if (strlen($clean) > 255 || strlen($path) > 200) {
            return null;
        }

        return new self($host, $port, $path, $clean, $environment);
    }

    /** La raíz de una API de WordPress guardada: `https://tienda.co/wp-json/imagina-growth/v1` → `https://tienda.co`. */
    public static function fromRestUrl(?string $restUrl): ?self
    {
        if (! is_string($restUrl) || $restUrl === '') {
            return null;
        }
        if (str_contains($restUrl, 'rest_route=')) {
            return self::parse(strtok($restUrl, '?') ?: null);
        }

        return self::parse((string) preg_replace('~/[^/]+/imagina-growth/v1/?$~i', '', $restUrl));
    }

    /** Para mostrarla y para guardarla una sola vez: `staging.tienda.co`, `tienda.co/copia`. */
    public function label(): string
    {
        return $this->host.($this->port !== null ? ':'.$this->port : '').$this->path;
    }

    public function key(): string
    {
        return hash('sha256', $this->label());
    }

    public function same(self $other): bool
    {
        return $this->canonical() === $other->canonical();
    }

    /** ¿Es la dirección confirmada de la tienda? Sin una dirección guardada que se pueda comparar, se da por buena. */
    public function belongsTo(Site $site): bool
    {
        $base = self::parse($site->url);
        $known = array_filter([$base, self::fromRestUrl($site->rest_url)]);
        if ($known === []) {
            return true;
        }
        foreach ((array) ($site->domains ?? []) as $domain) {
            $known[] = is_string($domain) ? self::parse('https://'.$domain.($base !== null ? $base->path : '')) : null;
        }
        foreach ($known as $address) {
            if ($address !== null && $this->same($address)) {
                return true;
            }
        }

        return false;
    }

    /** ¿Tiene pinta de copia de prueba o de dirección prestada? Solo sirve para sugerir la respuesta: siempre se pregunta. */
    public function looksLikeTest(): bool
    {
        if ($this->environment !== null && $this->environment !== 'production') {
            return true;
        }
        if (filter_var(trim($this->host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        foreach (self::TEST_DOMAINS as $domain) {
            if ($this->host === $domain || str_ends_with($this->host, '.'.$domain)) {
                return true;
            }
        }
        // El dominio registrado no dice nada («beta.co» es una marca): cuentan lo que va antes y las carpetas.
        $labels = array_slice(explode('.', $this->host), 0, -2);
        $words = preg_split('~[^a-z0-9]+~', implode('-', $labels).'-'.$this->path) ?: [];

        return array_filter($words, fn (string $w): bool => in_array(rtrim($w, '0123456789'), self::TEST_WORDS, true)) !== [];
    }

    /** La misma API de WordPress en la dirección nueva. */
    public function restUrl(?string $old): string
    {
        $base = self::fromRestUrl($old);
        $tail = '/wp-json/imagina-growth/v1/';
        if ($base !== null && is_string($old)) {
            $path = (string) parse_url($old, PHP_URL_PATH);
            $query = parse_url($old, PHP_URL_QUERY);
            $prefix = (string) parse_url($base->url, PHP_URL_PATH);
            $tail = ($prefix !== '' && str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path).(is_string($query) && $query !== '' ? '?'.$query : '');
        }

        return $this->url.'/'.ltrim($tail, '/');
    }

    /** Sin el idioma del subdominio ni el de la última carpeta. */
    private function canonical(): string
    {
        $host = $this->host;
        $labels = explode('.', $host);
        if (count($labels) > 2 && self::isLanguage($labels[0])) {
            $host = implode('.', array_slice($labels, 1));
        }
        $segments = explode('/', $this->path);
        if (count($segments) > 1 && self::isLanguage($segments[count($segments) - 1])) {
            array_pop($segments);
        }

        return $host.($this->port !== null ? ':'.$this->port : '').implode('/', $segments);
    }

    private static function isLanguage(string $code): bool
    {
        return preg_match('~^([a-z]{2})(?:[-_][a-z]{2,4})?$~', $code, $m) === 1 && in_array($m[1], self::LANGUAGES, true);
    }

    /** En minúsculas, sin `www.` ni punto final y con las letras especiales como las escribe el DNS. */
    private static function host(string $host): ?string
    {
        $host = rtrim(strtolower($host), '.');
        if ($host !== '' && preg_match('~[^\x20-\x7e]~', $host) === 1) {
            $ascii = function_exists('idn_to_ascii') && mb_check_encoding($host, 'UTF-8') ? idn_to_ascii(mb_strtolower($host), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
            $host = is_string($ascii) ? $ascii : '';
        }
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        return $host !== '' && strlen($host) <= 190 && preg_match('~^(?:[a-z0-9](?:[a-z0-9.\-_]*[a-z0-9])?|\[[0-9a-f:.]+\])$~', $host) === 1 ? $host : null;
    }
}
