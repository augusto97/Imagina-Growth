<?php

use App\Domain\Commerce\Feed\FeedProblem;
use App\Domain\Commerce\Feed\Source\FeedReading;
use App\Domain\Commerce\Feed\Source\FeedUrl;
use App\Domain\Commerce\Feed\Source\ReadFeed;
use App\Support\Net\HostResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\Support\FeedFiles;

/*
 * Bajar el archivo de productos (0.95.0, docs/diseno/en-cualquier-web.md §4): preguntando si cambió, siguiendo las páginas de Shopify, sin entrar a la
 * red interna y sin que el enlace, que puede traer una clave, quede en ningún registro.
 */

function feedLink(string $url, ?string $etag = null, ?string $modified = null): FeedReading
{
    return app(ReadFeed::class)->link($url, $etag, $modified);
}

function feedFails(Closure $read): ?FeedProblem
{
    try {
        $read();
    } catch (FeedProblem $e) {
        return $e;
    }

    return null;
}

/** @return list<string> */
function feedTitles(FeedReading $reading): array
{
    return array_map(fn (string $line) => json_decode($line, true)['title'], file($reading->path, FILE_IGNORE_NEW_LINES));
}

afterEach(fn () => FeedFiles::clean());

it('baja el archivo y guarda con qué preguntar si cambió', function () {
    Http::fake(fn () => Http::response(FeedFiles::rss([FeedFiles::item('1', 'Tenis'), FeedFiles::item('2', 'Gorra')]), 200, ['ETag' => '"abc"', 'Last-Modified' => 'Wed, 23 Dec 2026 10:00:00 GMT']));
    $reading = feedLink('https://mitienda.com/feeds/google.xml');

    expect($reading->unchanged)->toBeFalse()->and($reading->format)->toBe('google_xml')->and($reading->items)->toBe(2)->and($reading->etag)->toBe('"abc"')
        ->and($reading->lastModified)->toBe('Wed, 23 Dec 2026 10:00:00 GMT')->and(feedTitles($reading))->toBe(['Tenis', 'Gorra'])
        ->and(feedLink('https://mitienda.com/feeds/google.xml')->hash)->toBe($reading->hash);
});

it('si el servidor dice que no cambió, no lo vuelve a leer', function () {
    Http::fake(['mitienda.com/*' => Http::response('', 304)]);
    $reading = feedLink('https://mitienda.com/feeds/google.xml', '"abc"', 'Wed, 23 Dec 2026 10:00:00 GMT');

    expect($reading->unchanged)->toBeTrue();
    Http::assertSent(fn (Request $r) => $r->header('If-None-Match') === ['"abc"'] && $r->header('If-Modified-Since') === ['Wed, 23 Dec 2026 10:00:00 GMT']);
});

it('sigue las páginas de la colección de Shopify hasta que no traen nada nuevo', function () {
    $page = fn (int $from, int $to) => FeedFiles::shopify(array_map(fn (int $i) => ['id' => (string) $i, 'title' => 'P'.$i, 'handle' => 'p-'.$i, 'variants' => [['title' => 'Default Title', 'price' => '10.00']]], range($from, $to)));
    Http::fake(fn (Request $r) => Http::response(match (true) {
        str_contains($r->url(), 'otra.com') => $page(1, 3), // una web que no entiende `page` devuelve siempre lo mismo
        str_contains($r->url(), 'page=2') => $page(3, 5), // uno repetido: se movió mientras se leía
        str_contains($r->url(), 'page=3') => FeedFiles::shopify([]),
        default => $page(1, 3),
    }));
    $reading = feedLink('https://mitienda.com/collections/all.atom');

    expect($reading->format)->toBe('shopify')->and(feedTitles($reading))->toBe(['P1', 'P2', 'P3', 'P4', 'P5'])->and($reading->etag)->toBeNull();
    Http::assertSentCount(3);

    expect(feedLink('https://otra.com/collections/all.atom')->items)->toBe(3);
});

it('si una página falla, no se queda con la mitad', function () {
    Sleep::fake();
    $page = FeedFiles::shopify([['id' => '1', 'title' => 'P1', 'handle' => 'p-1', 'variants' => [['title' => 'Default Title', 'price' => '10.00']]]]);
    Http::fake(fn (Request $r) => str_contains($r->url(), 'page=2') ? Http::response('', 500) : Http::response($page));

    expect(feedFails(fn () => feedLink('https://mitienda.com/collections/all.atom'))?->reason)->toBe('http_error');
});

it('espera un poco si la tienda pide ir más despacio', function () {
    Sleep::fake();
    Http::fake(['mitienda.com/*' => Http::sequence()->push('', 429, ['Retry-After' => '3'])->push(FeedFiles::rss([FeedFiles::item('1', 'Tenis')]))]);

    expect(feedLink('https://mitienda.com/f.xml')->items)->toBe(1);
    Sleep::assertSleptTimes(1);
});

it('dice en qué falló', function (mixed $response, string $reason, array $params) {
    Sleep::fake();
    Http::fake(['mitienda.com/*' => $response]);
    $problem = feedFails(fn () => feedLink('https://mitienda.com/f.xml'));

    expect($problem?->reason)->toBe($reason)->and($problem->params)->toMatchArray($params);
})->with([
    'no existe' => [fn () => Http::response('No está', 404), 'not_found', []],
    'pide entrar' => [fn () => Http::response('', 401), 'login', []],
    'un firewall' => [fn () => Http::response('<title>Just a moment...</title>', 403, ['cf-mitigated' => 'challenge']), 'blocked', ['firewall' => 'cloudflare', 'status' => 403]],
    'un firewall que dice que todo está bien' => [fn () => Http::response('<!DOCTYPE html><html><head><title>Just a moment...</title></head></html>', 200), 'blocked', ['firewall' => null]],
    'una página' => [fn () => Http::response('<!DOCTYPE html><html><body>Inicia sesión</body></html>', 200), 'page', []],
    'se cayó' => [fn () => Http::response('', 503), 'http_error', ['status' => 503]],
    'insiste en ir despacio' => [fn () => Http::response('', 429), 'blocked', ['status' => 429]],
    'nada' => [fn () => Http::response('', 200), 'empty', []],
]);

it('no entra a la red interna, ni directo ni por una redirección', function () {
    config(['igr.webhooks.allow_private_urls' => false]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['mitienda.com' => ['93.184.216.34'], 'interna.com' => ['10.0.0.5']][$host] ?? [];
        }
    });
    Http::fake(fn (Request $r) => str_contains($r->url(), 'salta') ? Http::response('', 302, ['Location' => 'https://interna.com/feed.xml'])
        : (str_contains($r->url(), 'meta') ? Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/']) : Http::response(FeedFiles::rss([FeedFiles::item('1', 'Tenis')]))));

    expect(feedFails(fn () => feedLink('https://interna.com/feed.xml'))?->reason)->toBe('unsafe_url')
        ->and(feedFails(fn () => feedLink('https://mitienda.com/salta.xml'))?->reason)->toBe('unsafe_url')
        ->and(feedFails(fn () => feedLink('https://mitienda.com/meta.xml'))?->reason)->toBe('unsafe_url')
        ->and(feedFails(fn () => feedLink('http://127.0.0.1/feed.xml'))?->reason)->toBe('unsafe_url')
        ->and(feedFails(fn () => feedLink('https://noexiste.com/feed.xml'))?->reason)->toBe('unreachable')
        ->and(feedFails(fn () => feedLink('file:///etc/passwd'))?->reason)->toBe('invalid_url')
        ->and(feedLink('https://mitienda.com/bien.xml')->items)->toBe(1);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'interna.com') || str_contains($r->url(), '169.254'));
});

it('sigue una redirección a otra dirección pública, sin llevarle la clave de la primera', function () {
    Http::fake(fn (Request $r) => str_contains($r->url(), 'mitienda.com') ? Http::response('', 301, ['Location' => 'https://cdn.plataforma.com/feed.xml']) : Http::response(FeedFiles::rss([FeedFiles::item('1', 'Tenis')])));

    expect(feedLink('https://ana:secreta@mitienda.com/f.xml')->items)->toBe(1);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://mitienda.com/f.xml' && $r->header('Authorization') === ['Basic '.base64_encode('ana:secreta')]);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://cdn.plataforma.com/feed.xml' && ! $r->hasHeader('Authorization'));
});

it('el enlace no queda en los registros, tampoco cuando no contesta', function () {
    $written = [];
    Log::listen(function ($message) use (&$written) {
        $written[] = $message->message.json_encode($message->context);
    });
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out for https://mitienda.com/f.xml?token=SECRETA'));
    $problem = feedFails(fn () => feedLink('https://mitienda.com/f.xml?token=SECRETA'));

    expect($problem?->reason)->toBe('timeout')->and($problem->getMessage())->not->toContain('SECRETA')->and($problem->getPrevious())->toBeNull()
        ->and(implode('', $written))->not->toContain('SECRETA');
});

it('muestra el enlace recortado, sin lo que pueda ser una clave', function () {
    expect(FeedUrl::short('https://www.mitienda.com/feeds/google.xml'))->toBe('mitienda.com/feeds/google.xml')
        ->and(FeedUrl::short('https://mitienda.com/feeds/google.xml?token=SECRETA'))->toBe('mitienda.com/feeds/google.xml?…')
        ->and(FeedUrl::short('https://ana:secreta@mitienda.com/f.xml'))->toBe('mitienda.com/f.xml')
        ->and(FeedUrl::short('https://app.com/export/9f8a7b6c5d4e3f2a1b0c9d8e/productos.xml'))->toBe('app.com/export/…/productos.xml')
        ->and(FeedUrl::short('https://app.com/export/9f8a7b6c5d4e3f2a1b0c9d8e.xml'))->toBe('app.com/export/….xml')
        ->and(FeedUrl::short('https://mitienda.com/collections/all.atom'))->toBe('mitienda.com/collections/all.atom');
});

it('lee un archivo subido', function () {
    $reading = app(ReadFeed::class)->file(FeedFiles::put((string) gzencode(FeedFiles::rss([FeedFiles::item('1', 'Tenis')]))));

    expect($reading->items)->toBe(1)->and($reading->etag)->toBeNull();
});
