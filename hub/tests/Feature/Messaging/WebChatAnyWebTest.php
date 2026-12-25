<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Support\ProductPage;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * El chat en una web sin nuestro plugin (0.95.0, docs/diseno/en-cualquier-web.md §2 y §3): sale con la línea de código, sin una versión del plugin de
 * por medio, y el agente sabe qué producto está mirando quien escribe aunque la plataforma lo llame de otra manera.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Ropa Demo');
    $this->shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'persona_name' => 'Sofía', 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->ai = FakeAiGateway::install();
});

function anyWebProduct(Site $site, string $id, string $url, string $name = 'Camiseta azul'): Product
{
    return app(CurrentWorkspace::class)->run(Workspace::query()->findOrFail($site->workspace_id), fn () => Product::query()->create([
        'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'external_id' => $id, 'type' => 'simple', 'name' => $name, 'permalink' => $url,
        'page_key' => ProductPage::key($url), 'price' => '45000.00', 'currency' => 'COP', 'status' => 'publish', 'stock_status' => 'instock', 'content_hash' => $id,
    ]));
}

/** Prende el chat del negocio por la API, como en «En el sitio». */
function anyWebChatOn(object $test): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $test->postJson("{$test->api}/onsite/widgets/{$id}/activate")->assertOk();

    return $id;
}

function anyWebSays(object $test, string $widget, string $text, ?array $page, ?string $token = null): TestResponse
{
    return $test->call('POST', '/p/'.$test->shop->public_key.'/chat/messages', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://mitienda.com', 'REMOTE_ADDR' => '181.50.2.1', 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
        json_encode(['aid' => 'aid-visita-0001', 'widget_id' => $widget, 'chat_token' => $token, 'user_token' => null, 'client_id' => 'c-'.Str::lower((string) Str::ulid()), 'text' => $text, 'page' => $page]));
}

function anyWebPolls(object $test, string $token, string $url, string $title): TestResponse
{
    return $test->call('GET', '/p/'.$test->shop->public_key.'/chat/messages?'.http_build_query(['t' => $token, 'v' => 5, 'page_url' => $url, 'page_title' => $title]), [], [], [],
        ['HTTP_ORIGIN' => 'https://mitienda.com', 'REMOTE_ADDR' => '181.50.2.1']);
}

/** Lo último que se le dijo a la IA del agente. */
function anyWebPrompt(object $test): string
{
    $requests = collect($test->ai->requests)->filter(fn ($r) => $r['request']->feature === 'sales_agent');

    return (string) json_encode($requests->last()['request']->messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

it('el chat sale en la web aunque no haya un plugin que lo traiga', function () {
    $widget = anyWebChatOn($this);
    $live = $this->withHeaders(['Origin' => 'https://mitienda.com'])->getJson('/p/'.$this->shop->public_key.'/widgets.json?page_type=product&path=/products/camiseta')->assertOk();

    expect(collect($live->json('widgets'))->pluck('id')->all())->toBe([$widget])->and($live->json('widgets.0.kind'))->toBe('web_chat');
});

it('el agente sabe qué producto mira quien escribe: manda el de la tienda, no el ID de la plataforma', function () {
    anyWebProduct($this->shop, 'CAM-88', 'https://mitienda.com/products/camiseta');
    $this->ai->reply('Sí, hay en talla M.');
    $widget = anyWebChatOn($this);

    anyWebSays($this, $widget, '¿Tienes este en talla M?', ['url' => 'https://www.mitienda.com/es/collections/nuevo/products/camiseta?variant=44&email=ana@correo.co', 'title' => 'Camiseta – Mi tienda', 'type' => 'product', 'product_id' => '7654321098765'])
        ->assertCreated();

    expect(anyWebPrompt($this))->toContain('la ficha del producto con id CAM-88')->not->toContain('7654321098765')->not->toContain('ana@correo.co');
});

it('también si la página no dice que es de un producto: lo dice la dirección', function () {
    anyWebProduct($this->shop, '88', 'https://mitienda.com/producto.php?id=88');
    anyWebProduct($this->shop, '99', 'https://mitienda.com/producto.php?id=99', 'Gorra');
    $this->ai->reply('Sí, claro.');
    $widget = anyWebChatOn($this);

    anyWebSays($this, $widget, '¿Cuánto vale?', ['url' => 'https://mitienda.com/producto.php?id=99&utm_source=ig', 'title' => 'Mi tienda', 'type' => 'other', 'product_id' => null])->assertCreated();

    expect(anyWebPrompt($this))->toContain('la ficha del producto con id 99');
});

it('si el archivo no trae esa dirección pero sí ese ID, sirve; si no trae ninguno, no se inventa', function () {
    anyWebProduct($this->shop, '555', 'https://mitienda.com/products/otra-direccion');
    $this->ai->reply('Sí.')->reply('Sí.');
    $widget = anyWebChatOn($this);

    $token = anyWebSays($this, $widget, '¿Hay en azul?', ['url' => 'https://mitienda.com/es/articulo/x', 'title' => 'Gorra', 'type' => 'product', 'product_id' => '555'])->assertCreated()->json('chat_token');
    expect(anyWebPrompt($this))->toContain('la ficha del producto con id 555');

    $this->travel(2)->minutes();
    anyWebSays($this, $widget, '¿Y este?', ['url' => 'https://mitienda.com/products/no-esta', 'title' => 'Bufanda', 'type' => 'product', 'product_id' => '777'], $token)->assertCreated();
    expect(anyWebPrompt($this))->toContain('«Bufanda»')->toContain(': la ficha de un producto')->not->toContain('777');
});

it('una dirección inventada no trae el producto de otro negocio', function () {
    $stranger = $this->scriptSite($this->workspaceFor($this->userWith2fa(), 'Otro negocio'), 'ajena.com', 'shopify');
    anyWebProduct($stranger, 'AJENO-1', 'https://ajena.com/products/secreto');
    $this->ai->reply('Hola.');
    $widget = anyWebChatOn($this);

    anyWebSays($this, $widget, 'Hola', ['url' => 'https://ajena.com/products/secreto', 'title' => 'Secreto', 'type' => 'product', 'product_id' => 'AJENO-1'])->assertCreated();

    expect(anyWebPrompt($this))->not->toContain('AJENO-1');
});

it('sigue sabiéndolo mientras la persona se queda en la página, y cambia cuando pasa a otra con el chat abierto', function () {
    anyWebProduct($this->shop, 'CAM-88', 'https://mitienda.com/products/camiseta');
    anyWebProduct($this->shop, 'GOR-90', 'https://mitienda.com/products/gorra', 'Gorra');
    $this->ai->reply('¡Hola!')->reply('Sí.')->reply('También.');
    $widget = anyWebChatOn($this);
    $camiseta = ['url' => 'https://mitienda.com/products/camiseta', 'title' => 'Camiseta', 'type' => 'product', 'product_id' => '1'];
    $token = anyWebSays($this, $widget, 'Hola', $camiseta)->assertCreated()->json('chat_token');

    // El navegador consulta cada pocos segundos con la dirección, sin decir qué producto es.
    $this->travel(5)->seconds();
    anyWebPolls($this, $token, 'https://mitienda.com/products/camiseta', 'Camiseta')->assertOk();
    $conversation = ($this->in)(fn () => Conversation::query()->sole());
    expect(WebChatPresence::lastSeen($this->ws->id, $conversation->id)['page'])->toMatchArray(['type' => 'product', 'title' => 'Camiseta']);

    // Pasa a otra ficha sin cerrar el chat: el último mensaje era de la camiseta, pero lo que mira ahora es la gorra.
    $this->travel(5)->seconds();
    anyWebPolls($this, $token, 'https://mitienda.com/products/gorra', 'Gorra')->assertOk();
    anyWebSays($this, $widget, '¿Y este cuánto vale?', null, $token)->assertCreated();
    expect(anyWebPrompt($this))->toContain('«Gorra»')->toContain('con id GOR-90')->not->toContain('CAM-88');
});
