<?php

use App\Domain\Commerce\Feed\Actions\ConnectProductFeed;
use App\Domain\Commerce\Feed\Actions\DecideProductFeed;
use App\Domain\Commerce\Feed\Actions\RefreshProductFeed;
use App\Domain\Commerce\Feed\Actions\RemoveProductFeed;
use App\Domain\Commerce\Feed\Actions\UseProductFeed;
use App\Domain\Commerce\Feed\FeedClock;
use App\Domain\Commerce\Feed\FeedStore;
use App\Domain\Commerce\Feed\Jobs\ProductFeedJob;
use App\Domain\Commerce\Feed\Source\FeedDownload;
use App\Domain\Commerce\Feed\Source\ReadFeed;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Notices\Models\Notice;
use App\Domain\Sites\Actions\RemoveSite;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FeedFiles;

/*
 * Mantener al día los productos del archivo (0.95.0, docs/diseno/en-cualquier-web.md §4): se cambia de una vez cuando ya se leyó completo, solo se
 * escribe lo que cambió, y un archivo malo nunca deja al negocio sin catálogo.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-24 15:00:00');
    $this->user = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->user, 'Mi tienda', 'COP');
    $this->site = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    app(CurrentWorkspace::class)->set($this->ws);
    $this->file = fn () => Http::response('', 500);
    Http::fake(fn ($request) => ($this->file)($request));
});

afterEach(fn () => FeedFiles::clean());

/** @param  list<array<string, string>>|string  $items */
function shopSends(array|string $items, array $headers = []): void
{
    $body = is_string($items) ? $items : FeedFiles::rss($items);
    test()->file = fn () => Http::response($body, 200, $headers);
}

/** Diez productos, o los que se digan. */
function shopItems(int $n = 10, string $price = '100000 COP'): array
{
    return array_map(fn (int $i) => FeedFiles::item('P'.$i, 'Producto '.$i, $price), range(1, $n));
}

function feedInUse(array|string|null $items = null, array $headers = []): ProductFeed
{
    shopSends($items ?? shopItems(), $headers);
    $draft = app(ConnectProductFeed::class)->link(test()->site, 'https://mitienda.com/f.xml?token=CLAVE', test()->user);
    app(UseProductFeed::class)->handle($draft->refresh());

    return ProductFeed::activeFor(test()->site) ?? throw new RuntimeException('No quedó en uso.');
}

function refreshFeed(ProductFeed $feed, bool $manual = false): ProductFeed
{
    app(RefreshProductFeed::class)->handle($feed->refresh(), $manual);

    return $feed->refresh();
}

/** @return array<string, string> nombre → precio de lo que se ofrece */
function onSale(): array
{
    return Product::withoutWorkspaceScope()->where('site_id', test()->site->id)->whereNull('deleted_at')->where('status', 'publish')->whereNull('parent_external_id')->orderBy('external_id')->pluck('price', 'name')->all();
}

it('nada entra al catálogo hasta decir que sí, y entonces entra todo', function () {
    shopSends([FeedFiles::item('1', 'Tenis', '150000 COP', ['product_type' => 'Calzado > Tenis']), FeedFiles::item('2', 'Gorra', 'Consultar')]);
    $draft = app(ConnectProductFeed::class)->link($this->site, 'https://mitienda.com/f.xml?token=CLAVE', $this->user)->refresh();

    expect($draft->status)->toBe('draft')->and($draft->task)->toBeNull()->and($draft->problem)->toBeNull()
        ->and($draft->look['products'])->toBe(2)->and($draft->look['sample'][0])->toMatchArray(['name' => 'Tenis', 'price' => '150000.00', 'currency' => 'COP', 'stock' => 'instock', 'image' => 'https://cdn.mitienda.com/1.jpg'])
        ->and($draft->look['notes'])->toBe([['key' => 'no_price', 'count' => 1, 'examples' => ['Gorra']]])
        ->and(onSale())->toBe([])
        ->and(DB::table('product_feeds')->value('url'))->not->toContain('CLAVE');

    app(UseProductFeed::class)->handle($draft);
    $feed = ProductFeed::activeFor($this->site);

    expect(onSale())->toBe(['Tenis' => '150000.00', 'Gorra' => '0.00'])
        ->and($feed)->toMatchArray(['id' => $draft->id, 'products' => 2, 'task' => null, 'look' => null, 'failures' => 0])
        ->and($feed->data_at->eq(now()))->toBeTrue()->and($feed->next_at->isFuture())->toBeTrue()
        ->and($feed->history[0])->toMatchArray(['kind' => 'started', 'products' => 2])
        ->and(Product::query()->firstWhere('external_id', '1'))->toMatchArray(['workspace_id' => $this->ws->id, 'product_feed_id' => $feed->id, 'source_updated_at' => null, 'status' => 'publish'])
        ->and(ProductCategory::query()->pluck('name')->all())->toEqualCanonicalizing(['Calzado', 'Tenis']);
});

it('solo escribe lo que cambió y cuenta qué fue', function () {
    $feed = feedInUse();
    DB::table('products')->update(['updated_at' => '2026-01-01 00:00:00']);
    $items = shopItems();
    $items[0]['price'] = '90000 COP';
    $items[1]['availability'] = 'out of stock';
    $items[2]['title'] = 'Producto tres';
    unset($items[3]);
    shopSends([...array_values($items), FeedFiles::item('N1', 'Nuevo')]);
    $this->travel(12)->hours();
    $feed = refreshFeed($feed);

    expect($feed->history[0])->toMatchArray(['kind' => 'updated', 'prices' => 1, 'new' => 1, 'back' => 0, 'sold_out' => 1, 'in_stock' => 0, 'other' => 1, 'removed' => 1, 'products' => 10])
        ->and($feed->products)->toBe(10)->and($feed->data_at->eq(now()))->toBeTrue()
        ->and(DB::table('products')->where('updated_at', '2026-01-01 00:00:00')->count())->toBe(6)
        ->and(onSale())->toHaveKey('Nuevo')->not->toHaveKey('Producto 4')
        ->and(Product::query()->firstWhere('external_id', 'P4'))->toMatchArray(['status' => 'deleted']);

    // Si vuelve, es el mismo: conserva su historia.
    $before = Product::query()->firstWhere('external_id', 'P4')->id;
    DB::table('products')->where('id', $before)->update(['purchases_30d' => 7]);
    shopSends(shopItems());
    $feed = refreshFeed($feed);
    expect($feed->history[0])->toMatchArray(['back' => 1, 'new' => 0, 'removed' => 1])
        ->and(Product::query()->firstWhere('external_id', 'P4'))->toMatchArray(['id' => $before, 'status' => 'publish', 'deleted_at' => null, 'purchases_30d' => 7]);
});

it('si la tienda dice que no cambió, el dato es de ahora y no se escribe nada', function () {
    $feed = feedInUse(headers: ['ETag' => '"v1"']);
    $asked = null;
    $this->file = function ($request) use (&$asked) {
        $asked = $request->header('If-None-Match');

        return Http::response('', 304);
    };
    $this->travel(12)->hours();
    DB::enableQueryLog();
    $feed = refreshFeed($feed);
    $written = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $q) => preg_match('/^(insert into|update|delete from) `products`/', $q) === 1);

    expect($asked)->toBe(['"v1"'])->and($written)->toBeEmpty()
        ->and($feed->data_at->eq(now()))->toBeTrue()->and($feed->changed_at->lt($feed->data_at))->toBeTrue()->and($feed->history[0]['kind'])->toBe('same')
        ->and($feed->history)->toHaveCount(2);

    // Sin ETag, el mismo contenido tampoco se vuelve a escribir.
    shopSends(shopItems());
    expect(refreshFeed($feed)->history[0]['kind'])->toBe('same');
});

it('guarda solo las últimas diez', function () {
    $feed = feedInUse();
    foreach (range(1, 12) as $i) {
        shopSends(shopItems(price: (100000 + $i).' COP'));
        $feed = refreshFeed($feed);
    }

    expect($feed->history)->toHaveCount(10)->and($feed->history[0]['prices'])->toBe(10);
});

it('un archivo que no abre deja el catálogo como estaba, y avisa una vez a la segunda seguida', function () {
    $feed = feedInUse();
    $this->file = fn () => Http::response('No está', 404);
    $this->travel(12)->hours();
    $feed = refreshFeed($feed);
    expect(onSale())->toHaveCount(10)->and($feed->failures)->toBe(1)->and($feed->problem['reason'])->toBe('not_found')->and($feed->data_at->diffInHours(now()))->toBe(12.0)
        ->and(Notice::query()->where('kind', 'product_feed.failing')->count())->toBe(0);

    $feed = refreshFeed($feed);
    refreshFeed($feed);
    $notice = Notice::query()->where('kind', 'product_feed.failing')->get();
    expect($notice)->toHaveCount(1)->and($notice[0]->title)->toContain('mitienda.com')->and($notice[0]->body)->not->toContain('CLAVE')
        ->and($feed->history[0])->toMatchArray(['kind' => 'failed', 'reason' => 'not_found']);

    shopSends(shopItems());
    expect(refreshFeed($feed))->toMatchArray(['failures' => 0, 'problem' => null, 'alerted_at' => null]);
});

it('un archivo cortado, vacío o que ahora es una página no toca el catálogo', function (string $body, string $reason) {
    $feed = feedInUse();
    shopSends($body);

    expect(refreshFeed($feed)->problem['reason'])->toBe($reason)->and(onSale())->toHaveCount(10);
})->with([
    'cortado' => [fn () => substr(FeedFiles::rss(shopItems()), 0, 1500), 'broken'],
    'vacío' => [fn () => FeedFiles::rss([]), 'empty'],
    'una página' => ['<!doctype html><html><body>Mantenimiento</body></html>', 'page'],
    'con entidades' => ['<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&x;</title></item></channel></rss>', 'unsafe_file'],
]);

it('si de repente trae menos de la mitad, pregunta antes de quitar los demás', function () {
    $feed = feedInUse(headers: ['ETag' => '"v1"']);
    shopSends(shopItems(4), ['ETag' => '"v2"']);
    $feed = refreshFeed($feed);

    expect(onSale())->toHaveCount(10)->and($feed->question)->toMatchArray(['kind' => 'fewer', 'before' => 10, 'after' => 4])->and($feed->history[0]['kind'])->toBe('held')
        ->and(Notice::query()->where('kind', 'product_feed.question')->count())->toBe(1);

    // Sigue igual en la siguiente: no se vuelve a preguntar por la campana, y no cuenta como que ya está al día.
    $this->travel(12)->hours();
    $feed = refreshFeed($feed);
    expect($feed->question['after'])->toBe(4)->and($feed->data_at->diffInHours(now()))->toBe(12.0)->and(Notice::query()->where('kind', 'product_feed.question')->count())->toBe(1);

    app(DecideProductFeed::class)->yes($feed, $this->user);
    expect(onSale())->toHaveCount(4)->and($feed->refresh())->toMatchArray(['question' => null, 'products' => 4])->and($feed->etag)->toBeNull();
});

it('si el archivo vuelve completo, se arregla solo y la pregunta desaparece', function () {
    $feed = feedInUse();
    shopSends(shopItems(4));
    $feed = refreshFeed($feed);
    shopSends(shopItems(11));

    expect(refreshFeed($feed)->question)->toBeNull()->and(onSale())->toHaveCount(11);
});

it('con un «no», se quedan los que estaban y no se vuelve a avisar', function () {
    $feed = feedInUse();
    shopSends(shopItems(4));
    app(DecideProductFeed::class)->no(refreshFeed($feed), $this->user);
    expect($feed->refresh()->question['answer'])->toBe('no')->and(onSale())->toHaveCount(10);

    $feed = refreshFeed($feed);
    expect($feed->question)->toMatchArray(['answer' => 'no', 'after' => 4])->and(Notice::query()->where('kind', 'product_feed.question')->count())->toBe(1);
    // Cambió de opinión: todavía puede.
    app(DecideProductFeed::class)->yes($feed, $this->user);
    expect(onSale())->toHaveCount(4);
});

it('si más de la mitad de los precios cambió de golpe, pregunta', function () {
    $feed = feedInUse();
    $items = [...array_slice(shopItems(price: '100 COP'), 0, 6), ...array_slice(shopItems(), 6)];
    shopSends($items);
    $feed = refreshFeed($feed);

    expect($feed->question)->toMatchArray(['kind' => 'prices', 'before' => 10, 'after' => 6])->and($feed->question['examples'][0])->toBe(['name' => 'Producto 1', 'from' => '100000.00', 'from_currency' => 'COP', 'to' => '100.00', 'to_currency' => 'COP'])
        ->and(onSale()['Producto 1'])->toBe('100000.00');
    app(DecideProductFeed::class)->yes($feed, $this->user);
    expect(onSale()['Producto 1'])->toBe('100.00');

    // Una rebaja del 50 % en todo no es un error.
    shopSends(shopItems(price: '50 COP'));
    shopSends(array_map(fn (array $i, int $n) => ['price' => $n < 6 ? '50 COP' : '50000 COP'] + $i, shopItems(), array_keys(shopItems())));
    expect(refreshFeed($feed)->question)->toBeNull()->and(onSale()['Producto 1'])->toBe('50.00');
});

it('si un día la moneda deja de venir, pregunta y no cambia nada', function () {
    $feed = feedInUse();
    shopSends(shopItems(price: '100000'));
    $feed = refreshFeed($feed);
    expect($feed->question)->toMatchArray(['kind' => 'currency', 'name' => 'Producto 1', 'raw' => '100000'])->and(onSale()['Producto 1'])->toBe('100000.00');

    app(DecideProductFeed::class)->answer($feed, ['currency' => 'COP'], $this->user);
    expect($feed->refresh()->question)->toBeNull()->and($feed->answers)->toBe(['currency' => 'COP'])->and($feed->history[0]['kind'])->toBe('same');
});

it('una oferta que termina cambia el precio a su hora, aunque el archivo no cambie', function () {
    $offer = FeedFiles::item('1', 'Tenis', '100000 COP', ['sale_price' => '80000 COP', 'sale_price_effective_date' => '2026-12-01/2026-12-24']);
    $feed = feedInUse([$offer, FeedFiles::item('2', 'Gorra')], ['ETag' => '"v1"']);
    expect(onSale()['Tenis'])->toBe('80000.00')->and($feed->offer_at->toIso8601String())->toBe('2026-12-25T05:00:00+00:00');

    $this->file = fn () => throw new RuntimeException('No hacía falta preguntarle a la tienda.');
    $this->travelTo('2026-12-25 05:05:00');
    $this->artisan('igr:products:refresh')->assertSuccessful();

    expect(onSale()['Tenis'])->toBe('100000.00')->and($feed->refresh())->toMatchArray(['offer_at' => null])->and($feed->history[0])->toMatchArray(['kind' => 'offers', 'prices' => 1])
        ->and($feed->data_at->toIso8601String())->toBe('2026-12-24T15:00:00+00:00');
});

it('se actualiza dos veces al día, a una hora distinta para cada negocio', function () {
    $feed = feedInUse();
    $other = $this->scriptSite($this->ws, 'otra.com', 'wix');
    $slots = collect([$this->site, $other])->map(fn (Site $s) => FeedClock::next($s->id, now()->toImmutable()));

    expect($slots[0]->diffInMinutes(FeedClock::next($this->site->id, $slots[0])))->toBe(720.0)
        ->and($slots[0]->eq($slots[1]))->toBeFalse()->and($feed->next_at->eq($slots[0]))->toBeTrue();

    shopSends(shopItems(11));
    $this->artisan('igr:products:refresh');
    expect(onSale())->toHaveCount(10);
    $this->travelTo($feed->next_at);
    $this->artisan('igr:products:refresh');
    expect(onSale())->toHaveCount(11)->and($feed->refresh()->next_at->isFuture())->toBeTrue();
});

it('dos actualizaciones a la vez no se pisan', function () {
    $feed = feedInUse();
    Queue::fake();
    $refresh = app(RefreshProductFeed::class);

    expect($refresh->handle($feed, true))->toBeTrue()->and($refresh->handle($feed->refresh(), true))->toBeFalse();
    Queue::assertPushed(ProductFeedJob::class, 1);

    // Un trabajo que se perdió no la deja «Actualizando» para siempre.
    $this->travel(46)->minutes();
    $this->artisan('igr:products:refresh');
    expect($feed->refresh()->task)->toBeNull()->and($feed->problem['reason'])->toBe('stalled');
});

it('si se quita o se cambia mientras se está leyendo, lo que llega después no lo devuelve', function () {
    $feed = feedInUse();
    $this->file = function () use ($feed) {
        app(RemoveProductFeed::class)->handle($feed->fresh());

        return Http::response(FeedFiles::rss(shopItems(12)));
    };
    refreshFeed($feed);
    expect(onSale())->toBe([])->and(ProductFeed::activeFor($this->site))->toBeNull()->and(Notice::query()->withoutGlobalScopes()->count())->toBe(0);

    // Un borrador que alguien descartó mientras se leía no deja nada guardado.
    $this->file = function () {
        app(ConnectProductFeed::class)->discard($this->site);

        return Http::response(FeedFiles::rss(shopItems(3)));
    };
    $before = Storage::disk('local')->allFiles();
    app(ConnectProductFeed::class)->link($this->site, 'https://mitienda.com/otro.xml', $this->user);
    expect(ProductFeed::draftFor($this->site))->toBeNull()->and(Storage::disk('local')->allFiles())->toBe($before);
});

it('una tienda con muchas páginas se lee por partes, para no ocupar la cola de los demás', function () {
    app()->bind(ReadFeed::class, fn () => new ReadFeed(app(FeedDownload::class), slice: 0));
    $page = fn (int $from, int $to) => FeedFiles::shopify(array_map(fn (int $i) => ['id' => (string) $i, 'title' => 'P'.$i, 'handle' => 'p-'.$i, 'variants' => [['title' => 'Default Title', 'price' => '10.00']]], range($from, $to)));
    $this->file = fn ($r) => Http::response(match (true) {
        str_contains($r->url(), 'page=2') => $page(4, 6),
        str_contains($r->url(), 'page=3') => FeedFiles::shopify([]),
        default => $page(1, 4),
    });
    $jobs = 0;
    Queue::before(function () use (&$jobs) {
        $jobs++;
    });
    $draft = app(ConnectProductFeed::class)->link($this->site, 'https://mitienda.com/collections/all.atom', $this->user)->refresh();

    expect($jobs)->toBe(3)->and($draft->look['products'])->toBe(6)->and($draft->task)->toBeNull()->and($draft->next_page)->toBeNull()->and(FeedStore::has($draft, FeedStore::PART))->toBeFalse();
    app(UseProductFeed::class)->handle($draft);

    // Una página que falla a mitad de camino: no queda ni la parte.
    $this->file = fn ($r) => str_contains($r->url(), 'page=2') ? Http::response('', 404) : Http::response($page(1, 4));
    $feed = refreshFeed(ProductFeed::activeFor($this->site));
    expect($feed->problem['reason'])->toBe('not_found')->and($feed->next_page)->toBeNull()->and(FeedStore::has($feed, FeedStore::PART))->toBeFalse()->and(onSale())->toHaveCount(6);
});

it('al quitar el archivo sus productos salen, y se puede deshacer durante una semana', function () {
    $feed = feedInUse();
    shopSends(array_slice(shopItems(), 0, 9));
    refreshFeed($feed);
    app(RemoveProductFeed::class)->handle($feed->refresh(), $this->user);
    expect(onSale())->toBe([])->and(ProductFeed::activeFor($this->site))->toBeNull();

    $this->travel(6)->days();
    $this->artisan('igr:products:refresh');
    app(RemoveProductFeed::class)->undo($feed->refresh(), $this->user);
    // El que ya no venía desde antes sigue fuera.
    expect(onSale())->toHaveCount(9)->and(ProductFeed::activeFor($this->site)?->id)->toBe($feed->id);

    app(RemoveProductFeed::class)->handle($feed->refresh(), $this->user);
    $this->travel(8)->days();
    $this->artisan('igr:products:refresh');
    expect(ProductFeed::query()->find($feed->id))->toBeNull()->and(Storage::disk('local')->allFiles('feeds'))->toBe([]);
});

it('al quitar la web se van también, y vuelven si se deshace', function () {
    $feed = feedInUse();
    app(RemoveSite::class)->handle($this->site);

    expect(onSale())->toBe([])->and($feed->refresh()->status)->toBe('removed');
});

it('cambiar el enlace muestra primero los del nuevo y conserva el historial', function () {
    $feed = feedInUse();
    shopSends([FeedFiles::item('P1', 'Producto 1', '100000 COP'), FeedFiles::item('Z', 'Otro')]);
    $draft = app(ConnectProductFeed::class)->link($this->site, 'https://mitienda.com/nuevo.xml', $this->user)->refresh();
    expect(onSale())->toHaveCount(10)->and($draft->id)->not->toBe($feed->id);

    app(UseProductFeed::class)->handle($draft);
    $feed->refresh();
    expect(onSale())->toBe(['Producto 1' => '100000.00', 'Otro' => '150000.00'])->and(ProductFeed::draftFor($this->site))->toBeNull()
        ->and($feed->url)->toBe('https://mitienda.com/nuevo.xml')->and($feed->history)->toHaveCount(2)->and($feed->question)->toBeNull();
});

it('un negocio no toca los productos de otro, y una tienda que ya no sigue no se actualiza', function () {
    $feed = feedInUse();
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra', 'COP');
    $site = $this->scriptSite($other, 'otra.com', 'wix');
    $mine = Product::withoutWorkspaceScope()->create(['workspace_id' => $other->id, 'site_id' => $site->id, 'external_id' => 'P1', 'type' => 'simple', 'name' => 'De otra', 'price' => '1.00', 'currency' => 'COP', 'status' => 'publish', 'content_hash' => 'x']);
    shopSends(shopItems(9));
    refreshFeed($feed);
    app(RemoveProductFeed::class)->handle($feed->refresh(), $this->user);

    expect($mine->refresh())->toMatchArray(['name' => 'De otra', 'deleted_at' => null]);
});
