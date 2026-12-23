<?php

use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\SitemapFile;
use App\Domain\Knowledge\Support\SitemapReader;
use App\Domain\Knowledge\Support\SitePages;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Net\Gunzip;
use App\Support\Net\ResponseTooLarge;
use App\Support\Tenancy\CurrentWorkspace;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * «Traer páginas de mi web» (0.85.0): dónde se buscan las páginas de un sitio y qué se dice cuando no se puede. Prefijo de las ayudas: «sp».
 */

const SP_XML = '<?xml version="1.0" encoding="UTF-8"?>';

/** Un mapa con estas páginas; `$before` es lo que otro plugin dejó antes del XML. */
function spPages(array $urls, string $before = ''): string
{
    return $before.SP_XML.'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'
        .implode('', array_map(fn (string $u): string => "<url><loc>{$u}</loc><image:image><image:loc>{$u}foto.jpg</image:loc></image:image></url>", $urls)).'</urlset>';
}

function spIndex(array $maps): string
{
    return SP_XML.'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        .implode('', array_map(fn (string $u): string => "<sitemap><loc>{$u}</loc></sitemap>", $maps)).'</sitemapindex>';
}

/**
 * Un sitio con estas direcciones; las demás responden 404.
 *
 * @param  array<string, mixed>  $answers  sin `https://`
 */
function spSite(array $answers): void
{
    spAsked(reset: true);
    Http::fake(function (Request $request) use ($answers) {
        $url = (string) preg_replace('~^https?://~', '', $request->url());
        spAsked((string) preg_replace('~^[^/]+~', '', $url));
        $answer = $answers[$url] ?? $answers['*'] ?? Http::response('no existe', 404);
        $answer = $answer instanceof Closure ? $answer() : $answer;

        return is_string($answer) ? Http::response($answer, 200, ['Content-Type' => 'text/xml']) : $answer;
    });
}

/** Desde qué IP salimos: la pone la conexión de verdad, que aquí no hay. */
function spFrom(string $ip): void
{
    Http::globalOptions(['on_stats' => fn (TransferStats $s): TransferStats => new TransferStats($s->getRequest(), $s->getResponse(), 0.1, null, ['local_ip' => $ip])]);
}

function spFind(string $address, ?string $restUrl = null, int $limit = 200): SitePages
{
    return app(SitemapReader::class)->find($address, $restUrl, $limit);
}

/**
 * Las direcciones que se le pidieron al sitio, sin el dominio (también las que no respondieron).
 *
 * @return list<string>
 */
function spAsked(?string $path = null, bool $reset = false): array
{
    static $asked = [];
    $asked = $reset ? [] : ($path === null ? $asked : [...$asked, $path]);

    return $asked;
}

it('usa el mapa que nombra robots.txt, también si tiene otro nombre', function () {
    spSite([
        'negocio.co/robots.txt' => "User-agent: *\nDisallow: /wp-admin/\n\nSitemap: https://negocio.co/mi-mapa.xml",
        'negocio.co/mi-mapa.xml' => spIndex(['https://negocio.co/post-sitemap.xml', 'https://negocio.co/page-sitemap.xml', 'https://negocio.co/category-sitemap.xml']),
        'negocio.co/page-sitemap.xml' => spPages(['https://negocio.co/', 'https://negocio.co/servicios/']),
        'negocio.co/post-sitemap.xml' => spPages(['https://www.negocio.co/noticias/apertura/']),
    ]);
    $found = spFind('https://negocio.co');
    // Primero las páginas y luego las entradas; la categoría ni se pide.
    expect(array_column($found->pages, 'url'))->toBe(['https://negocio.co/', 'https://negocio.co/servicios/', 'https://www.negocio.co/noticias/apertura/'])
        ->and(array_column($found->pages, 'title'))->toBe(['Inicio', 'Servicios', 'Apertura'])
        ->and($found->via)->toBe(SitePages::MAP)->and($found->foundIn)->toBe('https://negocio.co/mi-mapa.xml')->and($found->problem())->toBeNull()
        ->and(spAsked())->toBe(['/robots.txt', '/mi-mapa.xml', '/page-sitemap.xml', '/post-sitemap.xml']);
});

it('sin robots.txt prueba los nombres de siempre, y un sitio en una carpeta busca primero en la suya', function () {
    spSite(['negocio.co/wp-sitemap.xml' => spPages(['https://negocio.co/']), 'negocio.co/tienda/sitemap_index.xml' => spPages(['https://negocio.co/tienda/camisas/'])]);
    expect(array_column(spFind('negocio.co')->pages, 'url'))->toBe(['https://negocio.co/'])
        ->and(array_column(spFind('https://negocio.co/tienda')->pages, 'url'))->toBe(['https://negocio.co/tienda/camisas/']);
});

it('un dominio que dice «tag», «imagen» o «video» no se queda sin páginas', function (string $host) {
    spSite(["{$host}/robots.txt" => "Sitemap: https://{$host}/sitemap_index.xml", "{$host}/sitemap_index.xml" => spIndex(["https://{$host}/page-sitemap.xml", "https://{$host}/post_tag-sitemap.xml"]),
        "{$host}/page-sitemap.xml" => spPages(["https://{$host}/", "https://{$host}/contacto/"])]);
    expect(spFind($host)->pages)->toHaveCount(2);
})->with(['vintage.co', 'imagenvisual.com.co', 'videoproducciones.mx']);

it('lee un mapa que otro plugin ensució o que llega comprimido', function (mixed $answer) {
    spSite(['negocio.co/sitemap_index.xml' => $answer]);
    expect(array_column(spFind('negocio.co')->pages, 'url'))->toBe(['https://negocio.co/?a=1&b=2', 'https://negocio.co/precios/']);
})->with([
    'líneas en blanco antes del XML' => [fn () => spPages(['https://negocio.co/?a=1&amp;b=2', 'https://negocio.co/precios/'], "\n\n  ")],
    'la marca de codificación' => [fn () => spPages(['https://negocio.co/?a=1&amp;b=2', 'https://negocio.co/precios/'], "\u{FEFF}")],
    'un aviso de PHP' => [fn () => spPages(['https://negocio.co/?a=1&amp;b=2', 'https://negocio.co/precios/'], "<br />\n<b>Deprecated</b>: algo en <b>/home/x.php</b> on line <b>3</b><br />\n")],
    'un «&» sin escapar' => [fn () => spPages(['https://negocio.co/?a=1&b=2', 'https://negocio.co/precios/'])],
    'cortado a la mitad' => [fn () => substr(spPages(['https://negocio.co/?a=1&amp;b=2', 'https://negocio.co/precios/']), 0, -20)],
    'gzip que nadie pidió' => [fn () => Http::response(gzencode(spPages(['https://negocio.co/?a=1&amp;b=2', 'https://negocio.co/precios/'])), 200, ['Content-Encoding' => 'gzip', 'Content-Type' => 'text/xml'])],
    'un archivo .gz' => [fn () => Http::response(gzencode(spPages(['https://negocio.co/?a=1&amp;b=2', 'https://negocio.co/precios/'])), 200, ['Content-Type' => 'application/x-gzip'])],
]);

it('un archivo comprimido tiene el mismo tope que cualquier respuesta', function () {
    expect(Gunzip::upTo(gzencode('hola'), 4))->toBe('hola')
        ->and(fn () => Gunzip::upTo((string) gzencode(str_repeat('0', 5_000_000)), 1_000_000))->toThrow(ResponseTooLarge::class)
        ->and(Gunzip::upTo("\x1f\x8b".str_repeat('x', 40), 1000))->toBeNull();
    config(['igr-ai.knowledge.web_max_bytes' => 20_000]);
    spSite(['*' => Http::response(gzencode(str_repeat(' ', 5_000_000)), 200, ['Content-Encoding' => 'gzip'])]);
    expect(spFind('negocio.co')->problem()['reason'])->toBe('too_large');
});

it('no abre un mapa que pide archivos del servidor', function () {
    $body = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY y SYSTEM "file:///etc/passwd">]><urlset><url><loc>&y;</loc></url></urlset>';
    expect(SitemapFile::read($body, 1000))->toBeNull()->and(SitemapFile::read('<html><body>En mantenimiento</body></html>', 1000))->toBeNull()
        ->and(SitemapFile::read(SP_XML.'<!DOCTYPE y><html></html>', 1000))->toBeNull();
    // El de antes de la primera etiqueta (una página HTML pegada delante) no cuenta como del mapa.
    expect(SitemapFile::read('<!DOCTYPE html><br />'.spPages(['https://negocio.co/']), 10_000)?->pages)->toBe(['https://negocio.co/']);
});

it('un sitio que se mudó: usa las páginas del dominio nuevo; un mapa con las de otro negocio, no', function () {
    spSite([
        'viejo.co/robots.txt' => Http::response('', 301, ['Location' => 'https://nuevo.co/robots.txt']), 'nuevo.co/robots.txt' => 'Sitemap: https://nuevo.co/sitemap.xml',
        'nuevo.co/sitemap.xml' => spPages(['https://nuevo.co/', 'https://nuevo.co/contacto/']),
        'copia.co/sitemap.xml' => spPages(['https://original.co/', 'https://original.co/contacto/']),
    ]);
    expect(array_column(spFind('viejo.co')->pages, 'url'))->toBe(['https://nuevo.co/', 'https://nuevo.co/contacto/']);
    $copy = spFind('copia.co');
    expect($copy->pages)->toBe([])->and($copy->problem())->toMatchArray(['reason' => 'other_domain', 'detail' => 'original.co']);
});

it('sin mapa usa la lista de páginas de WordPress, con sus títulos', function () {
    $list = fn (array $rows) => Http::response(json_encode(array_map(fn (array $r): array => ['link' => $r[0], 'title' => ['rendered' => $r[1]]], $rows)), 200, ['Content-Type' => 'application/json']);
    $query = '?per_page=100&_fields=link,title';
    spSite([
        'negocio.co/wp-json/wp/v2/pages'.$query.'&orderby=menu_order&order=asc' => $list([['https://negocio.co/', 'Inicio'], ['https://negocio.co/precios/', 'Precios &#038; <em>planes</em>']]),
        'negocio.co/wp-json/wp/v2/posts'.$query => $list([['https://negocio.co/apertura/', '¡Abrimos!'], ['https://otro.co/x/', 'De otro']]),
        // Con los enlaces simples, la API va en `?rest_route=`: es la dirección que dio el plugin.
        'simple.co/?rest_route=/wp/v2/pages&per_page=100&_fields=link,title&orderby=menu_order&order=asc' => $list([['https://simple.co/?page_id=2', 'Quiénes somos']]),
    ]);
    $found = spFind('negocio.co');
    expect($found->pages)->toBe([['url' => 'https://negocio.co/', 'title' => 'Inicio'], ['url' => 'https://negocio.co/precios/', 'title' => 'Precios & planes'], ['url' => 'https://negocio.co/apertura/', 'title' => '¡Abrimos!']])
        ->and($found->via)->toBe(SitePages::WORDPRESS)
        ->and(spFind('https://simple.co', 'https://simple.co/?rest_route=/imagina-growth/v1/')->pages)->toBe([['url' => 'https://simple.co/?page_id=2', 'title' => 'Quiénes somos']]);
});

it('un mapa que tarda no deja a nadie esperando: pasa a la lista de WordPress', function () {
    $slow = fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds');
    spSite(['negocio.co/robots.txt' => 'Sitemap: https://negocio.co/sitemap_index.xml', 'negocio.co/sitemap_index.xml' => $slow,
        'negocio.co/wp-json/wp/v2/pages?per_page=100&_fields=link,title&orderby=menu_order&order=asc' => Http::response('[{"link":"https://negocio.co/","title":{"rendered":"Inicio"}}]')]);
    expect(spFind('negocio.co')->pages)->toHaveCount(1)->and(spAsked())->toHaveCount(4);
});

it('dice qué pasó cuando no se puede', function (mixed $answer, string $reason, ?int $status, int $asked) {
    spSite(['*' => $answer]);
    $found = spFind('negocio.co');
    expect($found->pages)->toBe([])->and($found->problem()['reason'])->toBe($reason)->and($found->problem()['status'])->toBe($status)->and(spAsked())->toHaveCount($asked);
})->with([
    'no existe' => [fn () => Http::response('', 404), 'not_found', 404, 7],
    'un firewall' => [fn () => Http::response('Forbidden', 403), 'blocked', 403, 7],
    'demasiadas visitas' => [fn () => Http::response('', 429), 'blocked', 429, 7],
    'usuario y contraseña' => [fn () => Http::response('', 401), 'login', 401, 7],
    'en mantenimiento' => [fn () => Http::response('Volvemos pronto', 503), 'server_error', 503, 7],
    'una página para todo' => [fn () => Http::response('<!DOCTYPE html><title>Mi negocio</title>'), 'not_sitemap', null, 7],
    'un mapa vacío' => [fn () => Http::response(spPages([]), 200), 'empty', null, 7],
    // Un sitio que no abre no se insiste: sería dejar a la persona mirando la pantalla.
    'no abre' => [fn () => throw new ConnectionException('cURL error 7: Failed to connect'), 'unreachable', null, 1],
    'un certificado malo' => [fn () => throw new ConnectionException('cURL error 60: SSL certificate problem'), 'unreachable', null, 1],
    'no responde' => [fn () => throw new ConnectionException('cURL error 28: Connection timed out'), 'timeout', null, 1],
]);

it('reconoce el firewall que no nos dejó entrar y la IP con la que llegamos', function (int $status, array $headers, string $body, ?string $firewall) {
    spFrom('1.1.1.1');
    spSite(['*' => Http::response($body, $status, $headers)]);
    $found = spFind('negocio.co');
    expect($found->problem())->toMatchArray(['reason' => 'blocked', 'status' => $status, 'detail' => $firewall])->and($found->seenFrom)->toBe('1.1.1.1');
})->with([
    'Cloudflare pide un reto' => [403, ['cf-mitigated' => 'challenge'], '<title>Just a moment...</title>', 'cloudflare'],
    'Cloudflare bloquea' => [403, [], '<title>Attention Required! | Cloudflare</title><div class="cf-error-details">', 'cloudflare'],
    'Wordfence' => [503, [], 'Your access to this service has been limited. Generated by Wordfence', 'wordfence'],
    'un reto con 200' => [200, [], '<html><head><title>One moment, please...</title></head></html>', null],
    'el del hosting' => [403, [], 'Forbidden', null],
]);

describe('en la app', function () {
    beforeEach(function () {
        $this->owner = $this->userWith2fa();
        $this->ws = $this->workspaceFor($this->owner);
        $this->api = "/api/w/{$this->ws->publicId()}/agent/knowledge";
    });

    it('sin una web conectada se busca en la dirección que escriban', function () {
        spSite(['negocio.co/sitemap.xml' => spPages(['https://negocio.co/'])]);
        $this->actingAs($this->owner)->getJson("{$this->api}/web-pages")->assertOk()->assertJsonPath('problem.reason', 'no_site')->assertJsonPath('site_url', null);
        Http::assertNothingSent();
        $this->getJson("{$this->api}/web-pages?address=negocio.co")->assertOk()->assertJsonPath('site_url', 'https://negocio.co')->assertJsonPath('pages.0.url', 'https://negocio.co/')
            ->assertJsonPath('problem', null)->assertJsonPath('more', false);
        // Ni una dirección de adentro ni una que no lo es.
        config(['igr.webhooks.allow_private_urls' => false]);
        foreach (['http://127.0.0.1/', 'http://169.254.169.254/latest', 'ftp://negocio.co', 'no es una web', 'mitienda'] as $bad) {
            $this->getJson("{$this->api}/web-pages?address=".urlencode($bad))->assertUnprocessable()->assertJsonValidationErrors(['address']);
        }
    });

    it('dice en palabras qué pasó y cómo seguir, y ofrece solo las webs de este negocio', function () {
        $this->connectedSite($this->ws, 'negocio.co');
        $this->connectedSite($this->workspaceFor($this->userWith2fa(), 'Otro negocio'), 'ajeno.co');
        $wall = fn () => Http::response('<title>Just a moment...</title>', 403, ['cf-mitigated' => 'challenge']);
        spSite(['negocio.co/sitemap_index.xml' => $wall, 'negocio.co/sitemap.xml' => $wall, 'copia.co/sitemap.xml' => spPages(['https://negocio.co/'])]);
        $blocked = $this->actingAs($this->owner)->getJson("{$this->api}/web-pages")->assertOk();
        expect($blocked->json('problem.message'))->toContain('Cloudflare no nos dejó entrar a negocio.co')
            ->and($blocked->json('problem.firewall'))->toBe('cloudflare')->and($blocked->json('problem.tried.0'))->toBe(['url' => 'https://negocio.co/sitemap_index.xml', 'result' => 'No nos dejó entrar (403)'])
            ->and(array_column($blocked->json('sites'), 'url'))->toBe(['https://negocio.co']);
        $other = $this->getJson("{$this->api}/web-pages?address=copia.co")->assertOk();
        expect($other->json('problem.other'))->toBe('negocio.co')->and($other->json('problem.message'))->toContain('nombra páginas de otro dominio: negocio.co')->and($other->json('problem.firewall'))->toBeNull();
        // Quien solo atiende chats no busca ni importa.
        $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent, true))->getJson("{$this->api}/web-pages")->assertForbidden();
    });

    it('una página de la biblioteca que un firewall no deja leer dice con qué IP permitirla', function () {
        $page = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => KnowledgeSource::query()->sole());
        $answer = [fn () => Http::response('Generated by Wordfence', 503)];
        spFrom('1.1.1.1');
        spSite(['*' => function () use (&$answer) {
            return $answer[0]();
        }]);
        $this->actingAs($this->owner)->postJson("{$this->api}/web-import", ['pages' => [['url' => 'https://negocio.co/precios/', 'title' => 'Precios']]])->assertCreated();
        expect($page()->error)->toBe('blocked');
        $this->getJson($this->api)->assertOk()->assertJsonPath('seen_from', '1.1.1.1')->assertJsonPath('sources.0.error', 'blocked');
        // Ya permitida, se vuelve a leer y no queda nada que explicar.
        $answer[0] = fn () => Http::response('<html><body><main><h2>Precios</h2><p>La valoración cuesta $80.000.</p></main></body></html>', 200, ['Content-Type' => 'text/html']);
        $this->postJson("{$this->api}/sources/{$page()->publicId()}/resync")->assertSuccessful();
        expect($page()->status)->toBe('ready');
        $this->getJson($this->api)->assertJsonPath('seen_from', null);
    });
});
