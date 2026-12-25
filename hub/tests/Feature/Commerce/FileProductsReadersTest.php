<?php

use App\Domain\Commerce\Feed\Actions\RefreshProductFeed;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Comments\Support\CommentProducts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\WebChatRich;
use App\Domain\Onsite\Actions\ResolveQuizOutcome;
use App\Domain\SalesQuotes\Chat\QuoteOrder;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Rendering\LiquidTemplateRenderer;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;
use Tests\Support\FeedFiles;
use Tests\Support\FileShop;

/*
 * Los productos de un archivo sirven en todo lo que usa productos (0.95.0, docs/diseno/en-cualquier-web.md §4): la bandeja, el chat de la web, los
 * comentarios, los correos, el quiz y las cotizaciones. Lo que el archivo no dice no se inventa, y un precio de hace días no se manda como si fuera de hoy.
 */

uses(TeamApprovalFixtures::class, FileShop::class);

beforeEach(function () {
    $this->travelTo('2026-12-23 15:30:00'); // miércoles, 10:30 a. m. en Bogotá
    $this->setUpTeamApprovals();
    $this->site = $this->fileShop($this->ws, $this->owner);
    $this->from = fn (string $local, ?Site $site = null) => $this->fileFrom($site ?? $this->site, CarbonImmutable::parse($local, 'America/Bogota'));
    $this->chat = function (): string {
        FakeAiGateway::install()->reply('¡Hola!');
        $this->says('Hola');

        return ($this->in)(fn () => Conversation::query()->sole()->publicId());
    };
    $this->send = fn (string $chat, array $what) => $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat}/messages", $what + ['client_id' => (string) Str::uuid()]);
    $this->product = fn (string $code): Product => ($this->in)(fn () => Product::query()->where('external_id', $code)->sole());
});

afterEach(fn () => FeedFiles::clean());

it('en la bandeja se eligen como los demás, con su fecha y sin carrito', function () {
    $list = fn (string $q = '') => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/products?q={$q}")->assertOk();
    $r = $list();
    $by = array_column($r->json('data'), null, 'name');
    expect($r->json('cart'))->toBeFalse()->and($r->json('catalog'))->toBe(['at' => now()->toIso8601String(), 'stale' => false])
        ->and($by['Tenis urbanos'])->toMatchArray(['id' => 'g:TENIS', 'price' => '179900.00', 'currency' => 'COP', 'in_stock' => true, 'cart' => false])
        ->and($by['Bufanda de lana']['price'])->toBeNull()->and($by['Gorra clásica']['in_stock'])->toBeFalse()
        ->and(array_column($list('bolso')->json('data'), 'name'))->toBe(['Bolso de mano']);

    // Con un catálogo de hace días no se enseña un precio que el mensaje no va a llevar.
    ($this->from)('2026-12-19 06:10');
    expect($list()->json('catalog.stale'))->toBeTrue()->and(array_filter(array_column($list()->json('data'), 'price')))->toBe([]);
});

it('una tienda con nuestro plugin sigue igual en la bandeja', function () {
    [$ws, $owner] = [$this->workspaceFor($owner = $this->userWith2fa(), 'Otra'), $owner];
    [$site] = $this->connectedSite($ws);
    $list = fn () => $this->actingAs($owner)->getJson("/api/w/{$ws->publicId()}/inbox/products")->assertOk();
    expect($list()->json())->toBe(['data' => [], 'cart' => true, 'catalog' => null]);
    app(CurrentWorkspace::class)->run($ws, fn () => Product::query()->create(['workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => '88', 'type' => 'simple', 'name' => 'Brocha', 'price' => '0', 'status' => 'publish', 'currency' => 'COP', 'content_hash' => md5('88')]));
    expect($list()->json('data.0'))->toMatchArray(['id' => '88', 'price' => '0.00', 'cart' => true])->and($list()->json('cart'))->toBeTrue();
});

it('una persona del equipo manda la ficha y las fotos con lo que dice el catálogo', function () {
    $chat = ($this->chat)();
    ($this->send)($chat, ['type' => 'product', 'product_id' => 'g:TENIS'])->assertSuccessful();
    expect(last($this->received()))->toStartWith("Tenis urbanos\n$179.900\nDisponible\nhttps://go.test/c/");
    // Del bolso no se sabe si hay, y la bufanda no tiene precio: el mensaje no lo inventa.
    ($this->send)($chat, ['type' => 'product', 'product_id' => 'BOLSO'])->assertSuccessful();
    expect(last($this->received()))->toStartWith("Bolso de mano\n$120.000\nhttps://go.test/c/");
    ($this->send)($chat, ['type' => 'product', 'product_id' => 'BUFANDA'])->assertSuccessful();
    expect(last($this->received()))->toStartWith("Bufanda de lana\nDisponible\nhttps://go.test/c/");

    ($this->send)($chat, ['type' => 'products', 'product_ids' => ['BOLSO']])->assertSuccessful();
    expect(Str::before((string) last($this->graph)['image']['caption'], "\nhttps://"))->toBe("Bolso de mano\n$120.000");
    ($this->send)($chat, ['type' => 'products', 'product_ids' => ['g:TENIS', 'BOLSO']])->assertSuccessful();
    expect(array_map(fn (array $c): string => $c['components'][1]['text'] ?? $c['body']['text'] ?? '', last($this->graph)['interactive']['action']['cards']))->toBe(["Tenis urbanos\n$179.900", "Bolso de mano\n$120.000"]);
    ($this->send)($chat, ['type' => 'product', 'product_id' => str_repeat('x', 65)])->assertUnprocessable();
    ($this->send)($chat, ['type' => 'product', 'product_id' => 'no-existe'])->assertUnprocessable();
});

it('con un catálogo de más de tres días, lo que manda el equipo lleva el enlace y no el precio', function () {
    $chat = ($this->chat)();
    ($this->from)('2026-12-19 06:10');
    ($this->send)($chat, ['type' => 'product', 'product_id' => 'g:TENIS'])->assertSuccessful();
    expect(last($this->received()))->toStartWith("Tenis urbanos\nhttps://go.test/c/");
    ($this->send)($chat, ['type' => 'products', 'product_ids' => ['g:TENIS']])->assertSuccessful();
    expect(Str::before((string) last($this->graph)['image']['caption'], "\nhttps://"))->toBe('Tenis urbanos');
});

it('en el chat, el enlace de una talla sale con la tarjeta de su producto', function () {
    FakeAiGateway::install()->callTool('get_product', ['product_id' => 'g:TENIS', 'search' => null])
        ->reply('Los negros en talla 40 cuestan $189.900: https://mitienda.com/products/tenis-urbanos?variant=T40N y la bufanda está aquí: https://mitienda.com/products/p-BUFANDA');
    $this->says('¿Cuánto valen los tenis?');
    $cards = fn (): array => array_map(fn (array $c): array => array_diff_key($c, ['url' => 1]), array_values(($this->in)(fn () => WebChatRich::cards($this->ws->id, Message::query()->where('direction', 'out')->get())))[0]);
    expect($cards())->toBe([
        // Es la talla que dijo, con su precio, no el «desde» del producto.
        ['kind' => 'product', 'title' => 'Tenis urbanos - 40, Negro', 'image' => 'https://cdn.mitienda.com/T40N.jpg', 'price' => '189900.00', 'currency' => 'COP'],
        ['kind' => 'product', 'title' => 'Bufanda de lana', 'image' => 'https://cdn.mitienda.com/BUFANDA.jpg', 'currency' => 'COP'],
    ]);

    ($this->from)('2026-12-19 06:10');
    expect(array_column($cards(), 'price'))->toBe([])->and(array_column($cards(), 'title'))->toHaveCount(2);
});

it('en los comentarios de las redes dice lo que sabe: ni «disponible» sin saberlo ni un precio de hace días', function () {
    $say = fn (string $comment, ?Site $site = null): array => array_column(($this->in)(fn () => app(CommentProducts::class)->find($this->ws->id, $comment, '')), 'text');
    expect($say('¿Precio de los tenis urbanos?')[0])->toStartWith('Tenis urbanos: desde $179.900. Disponible.')
        ->and($say('¿Y el bolso de mano?')[0])->toStartWith('Bolso de mano: $120.000. No sabemos si hay hoy.')
        ->and($say('¿La bufanda?')[0])->toStartWith('Bufanda de lana. Disponible.')->toContain('https://mitienda.com/products/p-BUFANDA');

    ($this->from)('2026-12-19 06:10');
    expect($say('¿Precio de los tenis urbanos?')[0])->toStartWith('Tenis urbanos. El precio y si hay están por confirmar: el catálogo es de hace días.')->not->toContain('179');

    $this->site->forceFill(['status' => 'removed', 'removed_at' => now()])->save();
    $this->fileShop($this->ws, $this->owner, [FeedFiles::item('2', 'Reloj importado', '45.00 USD')], 'relojes.com');
    expect($say('¿Precio del reloj?')[0])->toStartWith('Reloj importado: $45,00 USD. Disponible.');
});

it('en los correos salen los nuevos, los de su categoría y los que tienen precio', function () {
    $this->travel(1)->days();
    $new = [...FileShop::shoes(), FeedFiles::item('ABRIGO', 'Abrigo de lana', '320000 COP', ['sale_price' => '250000 COP', 'product_type' => 'Ropa']), FeedFiles::item('PIN', 'Pin de colección', '4.50 USD', ['product_type' => 'Ropa'])];
    $this->site->forceFill(['status' => 'removed', 'removed_at' => now()])->save();
    $site = $this->fileShop($this->ws, $this->owner, FileShop::shoes(), 'otra.com');
    Http::swap(new Factory);
    Http::fake(['otra.com/*' => fn () => Http::response(FeedFiles::rss($new))]);
    $this->travel(1)->hours();
    ($this->in)(fn () => app(RefreshProductFeed::class)->handle(ProductFeed::activeFor($site), true));

    $catalog = fn (string $list = 'novedades') => $this->actingAs($this->owner)->getJson("{$this->api}/templates/catalog?list={$list}")->assertOk();
    $r = $catalog();
    // Primero lo que llegó de último. Sin precio o agotado no se recomienda.
    expect(array_slice($r->json('products.*.name'), 0, 2))->toEqualCanonicalizing(['Abrigo de lana', 'Pin de colección'])
        ->and($r->json('products.*.name'))->not->toContain('Bufanda de lana', 'Gorra clásica')
        ->and($catalog('en_oferta')->json('products.*.name'))->toBe(['Abrigo de lana']);
    $clothes = array_column($r->json('categories'), 'id', 'name')['Ropa'];
    expect($catalog('categoria_'.$clothes)->json('products.*.name'))->toEqualCanonicalizing(['Abrigo de lana', 'Pin de colección']);

    // Cada precio en su moneda, aunque la plantilla use la del negocio.
    $template = ($this->in)(fn () => Template::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ropa', 'channel' => 'email', 'category' => 'marketing', 'subject' => 'Ropa',
        'body_html' => '<body>{% for p in catalogo.categoria_'.$clothes.' %}[{{ p.nombre }}: {{ p.precio | moneda }}{% if p.en_oferta %}, antes {{ p.precio_normal | moneda }}{% endif %}]{% endfor %}</body>']));
    $html = fn (): string => (string) preg_replace('/\s/u', '', strip_tags(html_entity_decode(($this->in)(fn () => app(LiquidTemplateRenderer::class)->render($template->publicId(), new RenderContext($this->ws->fresh(), null)))->html)));
    expect($html())->toContain('[Abrigodelana:$250.000,antes$320.000]')->toContain('[Pindecolección:US$4,50]');

    // Un correo le llega a mucha gente: con un catálogo de hace días van sin precio, y nada se anuncia en oferta.
    ($this->from)('2026-12-19 06:10', $site);
    expect($html())->toContain('[Abrigodelana:]')->toContain('[Pindecolección:]')->and($catalog('en_oferta')->json('products'))->toBe([]);
});

it('en el quiz se recomiendan por categoría o elegidos a mano, y el que no tiene precio solo si alguien lo eligió', function () {
    $shoes = ($this->in)(fn () => (string) ProductCategory::query()->where('name', 'Tenis')->sole()->external_id);
    $names = fn (array $rule): array => array_column(($this->in)(fn () => app(ResolveQuizOutcome::class)->products($this->site, $rule, 8)), 'price', 'name');
    expect($names(['category_ids' => [$shoes]]))->toBe(['Tenis urbanos' => '179900.00'])
        ->and($names(['product_ids' => ['BUFANDA', 'g:TENIS']]))->toBe(['Bufanda de lana' => '', 'Tenis urbanos' => '179900.00'])
        ->and($names(['max_price' => 200000]))->toHaveKeys(['Tenis urbanos', 'Bolso de mano'])->not->toHaveKey('Bufanda de lana');
    ($this->from)('2026-12-19 06:10');
    expect($names(['category_ids' => [$shoes]]))->toBe(['Tenis urbanos' => '']);
});

it('en una cotización el agente usa el código del archivo, y un precio de hace días lo revisa el equipo', function () {
    $long = str_repeat('A', 60).'-XL';
    $this->site->forceFill(['status' => 'removed', 'removed_at' => now()])->save();
    $this->site = $this->fileShop($this->ws, $this->owner, [...FileShop::shoes(), FeedFiles::item($long, 'Mesa de centro', '450000 COP')], 'otra.com');
    $rows = fn (array $want): array => ($this->in)(fn () => QuoteOrder::rows($this->ws, $this->site, [$want + ['quantity' => 2]]));

    expect($rows(['product_id' => $long])[0][0])->toMatchArray(['name' => 'Mesa de centro', 'price' => '450000.00', 'review' => null])
        ->and($rows(['product_id' => 'g:TENIS', 'variation_id' => 'T40N'])[0][0])->toMatchArray(['name' => 'Tenis urbanos - 40, Negro', 'price' => '189900.00', 'review' => null])
        ->and($rows(['product_id' => 'BOLSO'])[0][0]['review'])->toBe('El catálogo no dice si hay «Bolso de mano».')
        ->and($rows(['product_id' => 'BUFANDA'])[0][0]['price'])->toBeNull()
        ->and(array_column($rows(['product_id' => 'g:TENIS'])[1]['needs_option'][0]['options'], 'available', 'variation_id'))->toBe(['T38N' => true, 'T40N' => true, 'T41N' => false, 'T40B' => true]);
    ($this->from)('2026-12-19 06:10');
    expect($rows(['product_id' => $long])[0][0]['review'])->toBe('El precio de «Mesa de centro» es del catálogo del sábado 19 de diciembre y puede haber cambiado.');
});

it('la revisión nocturna del plugin no toca los productos de un archivo', function () {
    [$site, $secret] = $this->connectedSite($this->workspaceFor($owner = $this->userWith2fa(), 'Corporativa'));
    $ws = Workspace::query()->findOrFail($site->workspace_id);
    $row = fn (string $code, array $with = []) => app(CurrentWorkspace::class)->run($ws, fn () => Product::query()->create($with + ['workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => $code, 'type' => 'simple', 'name' => $code, 'status' => 'publish', 'content_hash' => md5($code)]));
    $row('10');
    $row('g:MESA')->forceFill(['product_feed_id' => strtoupper((string) Str::ulid())])->save();

    expect($this->signedJson('GET', '/v1/s/catalog/hashes?type=product', $site, $secret)->assertOk()->json('items.*.id'))->toBe(['10']);
});

it('una tienda con sus productos en un archivo responde por el negocio, también antes de poner el código', function () {
    $main = fn (): ?string => ($this->in)(fn () => Site::query()->mainSite()->first()?->host);
    // Una página que no vende, conectada antes, no le gana.
    ($this->in)(fn () => Site::query()->whereKey($this->site->id)->update(['created_at' => now(), 'platform' => 'other']));
    $page = $this->scriptSite($this->ws, 'corporativa.com', 'webflow');
    ($this->in)(fn () => Site::query()->whereKey($page->id)->update(['created_at' => now()->subYear()]));
    expect($main())->toBe('mitienda.com');
    ($this->in)(fn () => Site::query()->whereKey($this->site->id)->update(['status' => 'pending', 'connected_at' => null, 'script_seen_at' => null]));
    expect($main())->toBe('mitienda.com');
    // Sin el archivo, una web que todavía no está conectada no responde por nadie.
    ($this->in)(fn () => ProductFeed::query()->update(['status' => 'removed']));
    expect($main())->toBe('corporativa.com');

    // Y WooCommerce con nuestro plugin va antes que todas: es la que está en vivo.
    ($this->in)(fn () => ProductFeed::query()->update(['status' => 'active']));
    [$woo] = $this->connectedSite($this->ws);
    expect($main())->toBe($woo->host);
});
