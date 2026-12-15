<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * 0.27.0, C3 «Productos con foto»: desde la bandeja y desde el agente, hasta 3 productos, cada uno como foto con su pie
 * (nombre, precio y enlace rastreado) en los proveedores que mandan imágenes; en los demás, un texto como antes. Pasa por
 * SendPolicy (ventana de 24 h) y es idempotente por el `client_id` de la bandeja y por el turno del agente.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->graph = [];
    Http::fake([
        'graph.test/*' => function (HttpRequest $r) {
            $body = json_decode($r->body(), true);
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && isset($body['type'])) {
                $this->graph[] = $body;
            }

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]], 'recipient_id' => '1', 'message_id' => 'm_'.Str::random(6)]);
        },
        'tienda.co/wp-json/*' => Http::response(['ok' => true, 'data' => ['products' => [
            ['id' => '11', 'name' => 'Camisa de lino', 'price' => '89000', 'regular_price' => '120000', 'sale_price' => '89000', 'stock_status' => 'instock',
                'url' => 'https://tienda.co/p/camisa', 'image' => 'https://tienda.co/img/camisa.jpg', 'variations' => []],
            ['id' => '12', 'name' => 'Pantalón de dril', 'price' => '150000', 'regular_price' => '150000', 'sale_price' => '', 'stock_status' => 'instock',
                'url' => 'https://tienda.co/p/pantalon', 'image' => 'https://tienda.co/img/pantalon.jpg', 'variations' => []],
            // Sin foto https: sale como texto con su pie.
            ['id' => '13', 'name' => 'Sombrero vueltiao', 'price' => '60000', 'regular_price' => '60000', 'sale_price' => '', 'stock_status' => 'outofstock',
                'url' => 'https://tienda.co/p/sombrero', 'image' => 'http://tienda.co/img/sombrero.jpg', 'variations' => []],
        ]]]),
    ]);
});

function c3Inbound($test, string $id, string $text)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => $id, 'type' => 'text', 'text' => ['body' => $text], 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function c3Chat($test, ?string $accountId = null): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)
        ->when($accountId !== null, fn ($q) => $q->where('channel_account_id', $accountId))->latest('created_at')->firstOrFail());
}

function c3Send($test, Conversation $c, array $ids, ?string $clientId = null)
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/conversations/{$c->publicId()}/messages",
        ['type' => 'products', 'product_ids' => $ids, 'client_id' => $clientId ?? (string) Str::uuid()]);
}

/** @return list<Message> */
function c3Outbound($test, Conversation $c): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->orderBy('id')->get()->all());
}

function c3Catalog($test): void
{
    app(CurrentWorkspace::class)->run($test->ws, function () use ($test) {
        foreach ([
            ['21', 'Camisa de lino', '89000', '120000', '89000', 'https://tienda.co/img/camisa.jpg'],
            ['22', 'Pantalón de dril', '150000', '150000', '', 'https://tienda.co/img/pantalon.jpg'],
        ] as [$id, $name, $price, $regular, $sale, $image]) {
            DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => $id,
                'type' => 'simple', 'name' => $name, 'permalink' => 'https://tienda.co/producto/'.$id.'/', 'image_url' => $image,
                'price' => $price, 'regular_price' => $regular, 'sale_price' => $sale === '' ? null : $sale, 'currency' => 'COP', 'stock_status' => 'instock', 'status' => 'publish',
                'content_hash' => md5($name), 'created_at' => now(), 'updated_at' => now()]);
        }
    });
}

function c3Agent($test, string $mode): void
{
    app(CurrentWorkspace::class)->run($test->ws, fn () => AgentSettings::query()->create(['workspace_id' => $test->ws->id, 'enabled' => true, 'default_mode' => $mode,
        'max_steps' => 6, 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
}

it('desde la bandeja salen hasta 3 productos, cada uno como foto con su nombre, precio y enlace rastreado', function () {
    c3Inbound($this, 'wamid.P1', '¿Qué tienen en ropa de verano?')->assertOk();
    $c = c3Chat($this);

    c3Send($this, $c, ['12', '11', '13'])->assertCreated()->assertJsonPath('sent', 3)->assertJsonPath('status', 'queued');

    expect($this->graph)->toHaveCount(3)
        // En el orden elegido, no en el que respondió la tienda.
        ->and($this->graph[0]['type'])->toBe('image')
        ->and($this->graph[0]['image']['link'])->toBe('https://tienda.co/img/pantalon.jpg')
        ->and($this->graph[0]['image']['caption'])->toContain('Pantalón de dril')->toContain('$150.000')->toContain('https://go.test/c/')
        ->and($this->graph[1]['image']['link'])->toBe('https://tienda.co/img/camisa.jpg')
        ->and($this->graph[1]['image']['caption'])->toContain('Camisa de lino')->toContain('$89.000 (antes $120.000)')->toContain('https://go.test/c/')
        // La foto que no es https no se manda: el producto sale como texto, con su aviso de agotado.
        ->and($this->graph[2]['type'])->toBe('text')
        ->and($this->graph[2]['text']['body'])->toContain('Sombrero vueltiao')->toContain('Agotado por ahora')->toContain('https://go.test/c/');

    $out = c3Outbound($this, $c);
    expect($out)->toHaveCount(3)
        ->and(array_map(fn (Message $m) => (string) $m->idempotency_key, $out))->each->toStartWith("inbox:{$c->id}:")
        ->and(array_map(fn (Message $m) => substr((string) $m->idempotency_key, -2), $out))->toBe([':1', ':2', ':3'])
        ->and($out[0]->payload['media'])->toBe(['type' => 'image', 'url' => 'https://tienda.co/img/pantalon.jpg'])
        ->and($out[2]->payload)->not->toHaveKey('media');
    // En la historia, un evento por mensaje y el chat queda respondido.
    $events = ($this->in)(fn () => DB::table('conversation_events')->where('conversation_id', $c->id)->where('kind', 'message')->count());
    expect($events)->toBe(3)->and($c->fresh()->awaiting_since)->toBeNull();
});

it('repetir el envío con el mismo client_id no duplica las fotos', function () {
    c3Inbound($this, 'wamid.P2', 'Muéstrame las camisas')->assertOk();
    $c = c3Chat($this);
    $client = (string) Str::uuid();

    // En el número oficial, dos productos con foto https van en un solo carrusel (0.52.0).
    c3Send($this, $c, ['11', '12'], $client)->assertCreated()->assertJsonPath('sent', 1);
    c3Send($this, $c, ['11', '12'], $client)->assertOk()->assertJsonPath('status', 'duplicate');

    expect($this->graph)->toHaveCount(1)->and($this->graph[0]['interactive']['type'])->toBe('carousel')
        ->and($this->graph[0]['interactive']['action']['cards'])->toHaveCount(2)
        ->and(c3Outbound($this, $c))->toHaveCount(1);
});

it('con la ventana de 24 horas cerrada no sale ninguna foto', function () {
    c3Inbound($this, 'wamid.P3', 'Hola')->assertOk();
    $c = c3Chat($this);
    $this->travel(25)->hours();

    c3Send($this, $c, ['11', '12'])->assertUnprocessable()->assertJsonPath('reason', 'outside_24h_window')->assertJsonPath('sent', 0);

    expect($this->graph)->toBe([])->and(c3Outbound($this, $c))->toBe([]);
});

it('Messenger también manda las fotos (0.32.0, C9): cada producto es la foto como adjunto y después su pie', function () {
    $messenger = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
        'display_name' => 'Tienda', 'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token']]));
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '5551', 'time' => now()->getTimestampMs(), 'messaging' => [
        ['sender' => ['id' => '9001'], 'recipient' => ['id' => '5551'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_IN1', 'text' => '¿Precios?']],
    ]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body)->assertOk();
    $c = ($this->in)(fn () => Conversation::query()->where('channel_account_id', $messenger->id)->sole());
    $sends = fn () => collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && isset($r->data()['message']))
        ->map(fn (HttpRequest $r) => $r->data()['message'])->values();

    c3Send($this, $c, ['11', '12'])->assertCreated()->assertJsonPath('sent', 2);

    // La Send API no junta texto y adjunto en un mensaje: la foto primero y el pie aparte, por cada producto.
    expect($sends())->toHaveCount(4)
        ->and($sends()[0])->toBe(['attachment' => ['type' => 'image', 'payload' => ['url' => 'https://tienda.co/img/camisa.jpg', 'is_reusable' => false]]])
        ->and($sends()[1]['text'])->toContain('Camisa de lino')->toContain('$89.000 (antes $120.000)')->toContain('https://go.test/c/')
        ->and($sends()[2]['attachment']['payload']['url'])->toBe('https://tienda.co/img/pantalon.jpg')
        ->and($sends()[3]['text'])->toContain('Pantalón de dril')
        ->and(c3Outbound($this, $c))->toHaveCount(2)
        ->and(c3Outbound($this, $c)[0]->payload['media'])->toMatchArray(['type' => 'image', 'url' => 'https://tienda.co/img/camisa.jpg']);
});

it('pide de 1 a 10 productos (el carrusel del número oficial, 0.52.0)', function () {
    c3Inbound($this, 'wamid.P4', 'Hola')->assertOk();
    $c = c3Chat($this);

    c3Send($this, $c, array_map('strval', range(11, 21)))->assertUnprocessable()->assertJsonValidationErrors('product_ids');
    c3Send($this, $c, [])->assertUnprocessable()->assertJsonValidationErrors('product_ids');
    expect($this->graph)->toBe([]);
});

it('el pie lleva el precio de oferta, el anterior y el enlace; sin fotos, todo en un texto con la nota primero', function () {
    $camisa = ['id' => '1', 'name' => 'Camisa', 'price' => '89000', 'regular_price' => '120000', 'sale_price' => '89000', 'stock_status' => 'instock',
        'url' => 'https://tienda.co/p/camisa', 'image' => 'https://tienda.co/c.jpg'];
    $gorra = ['id' => '2', 'name' => 'Gorra', 'price' => '25.5', 'regular_price' => '', 'sale_price' => '', 'stock_status' => 'outofstock', 'url' => 'javascript:alert(1)', 'image' => null];

    expect(ProductPhotos::caption($camisa, 'COP'))->toBe("Camisa\n\$89.000 (antes \$120.000)\nhttps://tienda.co/p/camisa")
        ->and(ProductPhotos::caption($gorra, 'MXN'))->toBe("Gorra\n\$25,50 MXN\nAgotado por ahora")
        ->and(ProductPhotos::messages(true, [$camisa, $gorra], 'COP', 'Mira estas'))->toBe([
            ['text' => "Mira estas\n\nCamisa\n\$89.000 (antes \$120.000)\nhttps://tienda.co/p/camisa", 'media' => ['type' => 'image', 'url' => 'https://tienda.co/c.jpg']],
            ['text' => "Gorra\n\$26\nAgotado por ahora"], // en pesos, sin decimales
        ])
        ->and(ProductPhotos::messages(false, [$camisa, $gorra, $camisa, $gorra], 'COP'))->toHaveCount(1)
        ->and(ProductPhotos::messages(false, [$camisa, $gorra], 'COP', 'Mira estas')[0]['text'])->toStartWith("Mira estas\n\nCamisa");
});

it('el agente manda las fotos después de su respuesta, con la clave de su turno', function () {
    c3Catalog($this);
    c3Agent($this, 'auto');
    $ai = FakeAiGateway::install()->callTool('send_product_photos', ['product_ids' => ['22', '21', '99']])->reply('¡Claro! Te mando las fotos.');
    c3Inbound($this, 'wamid.A1', '¿Me muestras la camisa y el pantalón?')->assertOk();
    $c = c3Chat($this);
    if ($ai->requests === []) {
        ($this->in)(fn () => app(ConversationAgent::class)->onInbound($c->fresh(), Message::query()->where('provider_message_id', 'wamid.A1')->firstOrFail()));
    }

    expect($ai->requests[0]['tools'])->toContain('send_product_photos');
    $turn = ($this->in)(fn () => AgentTurn::query()->where('conversation_id', $c->id)->latest('id')->firstOrFail());
    // En el número oficial las dos fotos van en un carrusel (0.52.0), en el orden que eligió.
    $cards = $this->graph[1]['interactive']['action']['cards'] ?? [];
    expect($turn->validation['photos'] ?? null)->toBe(['Pantalón de dril', 'Camisa de lino'])
        ->and($this->graph)->toHaveCount(2)
        ->and($this->graph[0]['text']['body'])->toBe('¡Claro! Te mando las fotos.')
        ->and($this->graph[1]['interactive']['type'])->toBe('carousel')
        ->and($cards)->toHaveCount(2)
        ->and($cards[0]['header']['image']['link'])->toBe('https://tienda.co/img/pantalon.jpg')
        ->and($cards[0]['body']['text'])->toContain('Pantalón de dril')->toContain('$150.000')
        ->and($cards[0]['action']['parameters']['url'])->toStartWith('https://go.test/c/')
        ->and($cards[1]['body']['text'])->toContain('$89.000 (antes $120.000)');

    $keys = array_map(fn (Message $m) => (string) $m->idempotency_key, c3Outbound($this, $c));
    expect($keys)->toBe(["agent:{$turn->id}", "agent:{$turn->id}:photo:1"])
        // La respuesta del turno es el texto; las fotos son de la IA en la historia.
        ->and($turn->reply_message_id)->toBe(c3Outbound($this, $c)[0]->id)
        ->and(($this->in)(fn () => DB::table('conversation_events')->where('conversation_id', $c->id)->where('kind', 'message')->where('actor', 'ai')->count()))->toBe(2);
});

it('el agente no ofrece fotos en modo asistido ni en un número que no manda imágenes', function () {
    c3Catalog($this);
    c3Agent($this, 'assist');
    FakeMessageDispatcher::install();
    $ai = FakeAiGateway::install()->reply('Hola, ¿cuál te interesa?');
    c3Inbound($this, 'wamid.B1', 'Quiero ver camisas')->assertOk();
    $c = c3Chat($this);
    $inbound = ($this->in)(fn () => Message::query()->where('provider_message_id', 'wamid.B1')->firstOrFail());
    if ($ai->requests === []) {
        ($this->in)(fn () => app(ConversationAgent::class)->suggest($c->fresh()));
    }
    expect($ai->requests[0]['tools'])->toContain('search_products')->not->toContain('send_product_photos');

    // Un WhatsApp por Zender (solo texto), en automático.
    ($this->in)(function () use ($c) {
        $zender = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender', 'display_name' => 'Zender',
            'status' => 'active', 'is_default' => false, 'external_id' => 'z-1', 'config' => ['url' => 'https://zender.test', 'secret' => 'z', 'account' => '1']]);
        $c->forceFill(['channel_account_id' => $zender->id, 'ai_mode' => 'auto'])->save();
        AgentSettings::query()->where('workspace_id', $this->ws->id)->update(['default_mode' => 'auto']);
    });
    $ai = FakeAiGateway::install()->reply('Te cuento por aquí.');
    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($c->fresh(), $inbound->fresh()));
    expect($ai->requests[0]['tools'])->toContain('search_products')->not->toContain('send_product_photos');
});
