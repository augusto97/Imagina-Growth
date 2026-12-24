<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Knowledge\Support\WebFetcher;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Support\SiteKeys;

/**
 * «Ya lo pegué» (0.95.0, docs/diseno/en-cualquier-web.md §2.3): busca la línea en la página de inicio, sin la copia guardada, y si no está, en una o dos
 * de adentro. Contesta qué pasa con una de estas claves, y la pantalla la dice en palabras con qué hacer. Si la ve bien puesta, la web queda conectada
 * (`SeeWebLine`). Guarda la última respuesta en `web_installs`: lo que pasó, nunca lo que dice la página.
 *
 * Lo usan el botón de la app, el de la página para quien maneja la web y la revisión diaria (`ReviewWebLine`).
 */
final class CheckWebLine
{
    /** Está escrita en la página de inicio. */
    public const WORKS_HTML = 'works_html';

    /** Alguien abrió la web hace un momento, aunque no se vea escrita (Google Tag Manager, por ejemplo). */
    public const WORKS_VISIT = 'works_visit';

    public const TWICE = 'twice';

    /** La nuestra y, además, la de otra web. */
    public const ALSO_OTHER = 'also_other';

    /** Solo en una página de adentro: falta en las demás. */
    public const INNER_ONLY = 'inner_only';

    public const ABSENT = 'absent';

    public const OTHER = 'other';

    /** Se pegó como texto o quedó dentro de un comentario. */
    public const AS_TEXT = 'as_text';

    /** Está, pero la web no deja cargar nuestro servidor (`PageRules`). */
    public const CSP = 'csp';

    /** Con Google Tag Manager no se ve escrita: falta la primera visita o publicar. `container` dice si la página ya trae Google Tag Manager. */
    public const TAG_MANAGER = 'tag_manager';

    /** Lleva a otra dirección que no está en la lista. */
    public const MOVED = 'moved';

    public const CLOSED = 'closed';

    public const PASSWORD = 'password';

    public const BLOCKED = 'blocked';

    /** Se leyó la página y la línea está puesta. */
    public const PRESENT = [self::WORKS_HTML, self::TWICE, self::ALSO_OTHER, self::INNER_ONLY];

    /** Se leyó la página y no está. */
    public const MISSING = [self::ABSENT, self::OTHER, self::AS_TEXT, self::TAG_MANAGER];

    /** No se pudo leer: no dice nada de la línea. */
    public const UNREAD = [self::MOVED, self::CLOSED, self::PASSWORD, self::BLOCKED];

    /** El contenedor, no las medidas de Google (`gtag/js`), que muchas webs cargan sin él. */
    private const CONTAINER = '~googletagmanager\.com/(?:gtm\.js|ns\.html)|\bGTM-[A-Z0-9]{4,}\b~';

    /** `SeeWebLine` anota las visitas cada diez minutos: hasta aquí, una visita es de ahora. */
    private const RECENT_MINUTES = 15;

    /** Con la de inicio, tres páginas como mucho. */
    private const INNER_PAGES = 2;

    private const SECONDS = 18;

    private const FILES = '~\.(?:pdf|jpe?g|png|gif|webp|svg|zip|mp4|xml|json|css|js|ico|docx?|xlsx?)$~i';

    private const PRIVATE_PAGES = '~(?:^|/)(?:cart|carrito|carro|checkout|checkouts|pago|account|cuenta|mi-cuenta|my-account|login|ingresar|signin|register|registro|password|wp-admin|wp-login\.php|wp-json|cdn-cgi|feed)(?:/|$)~i';

    public function __construct(private readonly ReadPage $pages, private readonly SeeWebLine $see) {}

    /**
     * @param  bool  $tagManager  quien comprueba dice que la puso con Google Tag Manager, aunque el negocio no lo haya elegido
     * @return array{result: string, ...}
     */
    public function handle(Site $site, bool $tagManager = false): array
    {
        $install = WebInstall::for($site);
        $check = $this->read($site, $install, $install->html_page, tagManager: $tagManager);
        $install->forceFill(['checked_at' => now(), 'last_check' => $check]);
        if (in_array($check['result'], self::PRESENT, true)) {
            $install->sawLine($site, (string) ($check['page'] ?? '/'));
            $this->see->handle($site, visit: false);
        }
        $install->save();

        return $check;
    }

    /**
     * Mira la web sin anotar nada.
     *
     * @param  string|null  $also  la página donde se vio antes: si no está en la de inicio, es la primera que se mira
     * @param  bool  $review  la mirada de cada día: dice lo que hay en la página, aunque alguien acabe de abrir la web
     * @return array{result: string, ...}
     */
    public function read(Site $site, WebInstall $install, ?string $also = null, bool $review = false, bool $tagManager = false): array
    {
        $until = microtime(true) + self::SECONDS;
        $visited = fn (int $minutes): bool => $site->script_seen_at !== null && $site->script_seen_at->greaterThan(now()->subMinutes($minutes));
        $recent = ! $review && $visited(self::RECENT_MINUTES);
        $home = $this->pages->get(self::fresh($site->url), $until);
        $unread = $this->unread($site, $home);
        if ($unread !== null) {
            return $recent ? ['result' => self::WORKS_VISIT] : $unread;
        }
        // Si hay visitas, sus reglas de seguridad la dejan, digan lo que digan.
        $works = $visited($review ? 1440 : self::RECENT_MINUTES);
        $found = $this->inPage($site, $home, $works);
        if ($found !== null) {
            return $found;
        }
        if ($recent) {
            return ['result' => self::WORKS_VISIT];
        }
        $wrong = $this->wrong($site, $home->html);
        if ($wrong !== null) {
            return $wrong;
        }
        $container = preg_match(self::CONTAINER, $home->html) === 1;
        if ($tagManager || $install->throughTagManager($site)) {
            return ['result' => self::TAG_MANAGER, 'container' => $container];
        }
        foreach ($this->inner($site, $home, $also) as $url) {
            $page = $this->pages->get($url, $until);
            $there = $page->reason === null ? $this->inPage($site, $page, $works) : null;
            if ($there !== null) {
                return ['page' => (string) (parse_url($url, PHP_URL_PATH) ?: '/')] + ($there['result'] === self::CSP ? $there : ['result' => self::INNER_ONLY]);
            }
        }

        return ['result' => self::ABSENT, 'tag_manager' => $container];
    }

    /** @return array{result: string, ...}|null por qué no se pudo leer la página */
    private function unread(Site $site, WebPage $page): ?array
    {
        $to = WebAddress::read($page->url);
        if ($page->reason === WebPage::ELSEWHERE || ($page->reason === null && ! in_array(SiteKeys::host($page->url), $site->domains ?? [], true))) {
            return ['result' => self::MOVED, 'to' => $to->url !== null ? $to->label() : (string) parse_url($page->url, PHP_URL_HOST), 'can_add' => $to->url !== null];
        }

        return match ($page->reason) {
            null => null,
            WebPage::PASSWORD => ['result' => self::PASSWORD],
            WebPage::BLOCKED => ['result' => self::BLOCKED, 'firewall' => $page->firewall, 'ip' => $page->ip],
            default => ['result' => self::CLOSED, 'reason' => $page->reason] + ($page->reason === WebPage::HTTP_ERROR && $page->status >= 400 ? ['status' => $page->status] : []),
        };
    }

    /** @return array{result: string, ...}|null la línea de esta web en la página; null si no está */
    private function inPage(Site $site, WebPage $page, bool $works): ?array
    {
        $tags = WebLine::tags($page->html);
        $mine = array_values(array_filter($tags, fn (array $tag): bool => $tag['key'] === $site->public_key));
        // Hay programas de caché y plantillas que la cargan desde un script propio.
        if ($mine === [] && ! WebLine::in(RecognizeWeb::parts($page->html)['scripts'], $site)) {
            return null;
        }
        $calls = WebLine::calls($site);
        $blocked = $works ? [] : PageRules::blocked($page->headers['content-security-policy'] ?? '', $page->html, $page->url, $calls['files'], $calls['sends'], $mine[0]['nonce'] ?? null);

        return match (true) {
            $blocked !== [] => ['result' => self::CSP, 'allow' => $blocked],
            count($mine) > 1 => ['result' => self::TWICE, 'count' => count($mine)],
            count($tags) > count($mine) => ['result' => self::ALSO_OTHER] + $this->whose($site, $tags),
            default => ['result' => self::WORKS_HTML],
        };
    }

    /** @return array{result: string, ...}|null hay algo nuestro, pero no sirve */
    private function wrong(Site $site, string $html): ?array
    {
        $tags = WebLine::tags($html);

        return match (true) {
            $tags !== [] => ['result' => self::OTHER] + $this->whose($site, $tags),
            WebLine::in($html, $site) => ['result' => self::AS_TEXT],
            default => null,
        };
    }

    /**
     * De qué otra web es: solo se dice si es de este mismo negocio.
     *
     * @param  list<array{key: string, nonce: string|null}>  $tags
     * @return array{name: string|null}
     */
    private function whose(Site $site, array $tags): array
    {
        $keys = array_values(array_diff(array_column($tags, 'key'), [$site->public_key]));

        return ['name' => Site::query()->listed()->whereIn('public_key', $keys)->first()?->name];
    }

    /** @return list<string> una o dos páginas de adentro, sin el carrito, el pago ni la cuenta */
    private function inner(Site $site, WebPage $home, ?string $also): array
    {
        $origin = (string) preg_replace('~^(https?://[^/]+).*$~', '$1', $home->url);
        $urls = $also !== null && $also !== '/' ? [$origin.$also] : [];
        $first = (string) (parse_url($home->url, PHP_URL_PATH) ?: '/');
        foreach (preg_match_all('~<a\b[^>]*\bhref\s*=\s*["\']([^"\'\#?]+)~i', RecognizeWeb::parts($home->html)['tags'], $links) > 0 ? $links[1] : [] as $href) {
            $url = WebFetcher::resolve($home->url, html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5));
            $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
            if (preg_match('~^https?://~i', $url) === 1 && in_array(SiteKeys::host($url), $site->domains ?? [], true) && rtrim($path, '/') !== rtrim($first, '/') && $path !== '/'
                && preg_match(self::FILES, $path) !== 1 && preg_match(self::PRIVATE_PAGES, $path) !== 1) {
                $urls[] = $url;
            }
        }

        return array_slice(array_values(array_unique($urls)), 0, self::INNER_PAGES);
    }

    /** Con una marca que cambia, para no recibir la copia guardada de antes de pegarla. */
    private static function fresh(string $url): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'igr='.bin2hex(random_bytes(4));
    }
}
