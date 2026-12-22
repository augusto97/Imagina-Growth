<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Tasks\TaskReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MetaChatFixtures;

/*
 * El pedido que el cliente arma en el catálogo de WhatsApp (0.80.0): el chat muestra qué pidió, cuánto y el total, y la IA lo lee
 * y sigue la venta. Antes llegaba como «mensaje que solo se ve en la app» y nadie sabía qué había pedido.
 */

uses(MetaChatFixtures::class);

beforeEach(function () {
    $this->setUpMetaChat();
    $this->product = fn (string $external, string $name, ?string $sku = null, array $extra = []) => $this->in(fn () => Product::query()->create($extra + [
        'workspace_id' => $this->ws->id, 'site_id' => $this->siteId, 'external_id' => $external, 'type' => 'simple', 'sku' => $sku, 'name' => $name, 'price' => '45000', 'currency' => 'COP',
        'image_url' => 'https://tienda.test/'.$external.'.jpg', 'status' => 'publish', 'stock_status' => 'instock', 'content_hash' => sha1($external.$name)]));
    $this->siteId = $this->connectedSite($this->ws)[0]->id;
});

/** @param list<array{0: string, 1: int, 2: int|float, 3?: string}> $items */
function waOrder(object $test, string $id, array $items, ?string $text = null): Message
{
    return $test->waIn($id, ['type' => 'order', 'order' => array_filter(['catalog_id' => '194836987003835', 'text' => $text,
        'product_items' => array_map(fn (array $i) => ['product_retailer_id' => $i[0], 'quantity' => $i[1], 'item_price' => $i[2], 'currency' => $i[3] ?? 'COP'], $items)])]);
}

it('guarda el pedido con el nombre de cada producto, las cantidades y el total, y el chat lo muestra', function () {
    ($this->product)('101', 'Producto uno', 'P-1');
    ($this->product)('102', 'Producto dos', 'P-2');
    ($this->product)('103', 'Producto tres');
    // El mismo SKU en dos productos: no se sabe cuál pidió.
    ($this->product)('104', 'Talla S', 'REP');
    ($this->product)('105', 'Talla M', 'REP');
    // El producto de otro negocio nunca da el nombre.
    $other = $this->workspaceFor($this->owner);
    $otherSite = $this->connectedSite($other, 'otra.co')[0];
    app(CurrentWorkspace::class)->run($other, fn () => Product::query()->create(['workspace_id' => $other->id, 'site_id' => $otherSite->id, 'external_id' => '999',
        'type' => 'simple', 'sku' => 'AJENO', 'name' => 'De otro negocio', 'price' => '1', 'currency' => 'COP', 'status' => 'publish', 'content_hash' => sha1('x')]));

    $message = waOrder($this, 'wamid.ORD1', [['P-1', 2, 45000], ['P-2_102', 1, 10000.5], ['wc_post_id_103', 3, 1000], ['REP', 1, 500], ['AJENO', 1, 100]], '¿Me lo envían hoy?');

    $order = $message->payload['order'];
    expect($message->payload['type'])->toBe('order')->and($message->payload['text'])->toBe('¿Me lo envían hoy?')
        ->and(array_map(fn (array $i) => [$i['name'] ?? $i['id'], $i['qty'], $i['price']], $order['items']))
        ->toBe([['Producto uno', 2, '45000.00'], ['Producto dos', 1, '10000.50'], ['Producto tres', 3, '1000.00'], ['REP', 1, '500.00'], ['AJENO', 1, '100.00']])
        ->and($order['items'][0]['image'])->toBe('https://tienda.test/101.jpg')
        ->and($order['total'])->toBe('103600.50')->and($order['currency'])->toBe('COP');

    $chat = $this->chatOf($this->wa);
    $row = $this->in(fn () => app(InboxQuery::class)->detail($chat))['messages'][0];
    expect($row['type'])->toBe('order')->and($row['text'])->toBe('¿Me lo envían hoy?')->and($row['order']['items'][0]['name'])->toBe('Producto uno')
        ->and($chat->unread_count)->toBe(1)
        ->and(ChatPreview::line($message->payload))->toStartWith('Pedido: ¿Me lo envían hoy? · 2 × Producto uno');
});

it('lee el pedido como texto para la IA, el equipo y las acciones, aunque no haya escrito nada', function () {
    $message = waOrder($this, 'wamid.ORD2', [['P-9', 2, 45000], ['P-10', 1, 10000]]);
    $line = 'Hizo un pedido desde el catálogo de WhatsApp: 2 × P-9 ($45.000 cada uno); 1 × P-10 ($10.000). Total: $100.000';

    expect($message->payload)->not->toHaveKey('text')
        ->and(SharedContent::describe($message->payload))->toBe('['.$line.']')
        ->and(TaskReply::of(new ChatTask, [$message])->shared)->toBe($line);
});

it('sin precio o con monedas distintas no inventa un total, y un pedido vacío no rompe el chat', function () {
    $mixed = SharedContent::order(['product_items' => [['product_retailer_id' => 'A', 'quantity' => 1, 'item_price' => 10, 'currency' => 'COP'], ['product_retailer_id' => 'B', 'quantity' => 1, 'item_price' => 10, 'currency' => 'USD']]]);
    $noPrice = SharedContent::order(['product_items' => [['product_retailer_id' => 'A', 'quantity' => 2, 'item_price' => 10, 'currency' => 'COP'], ['product_retailer_id' => 'B', 'quantity' => 1]]]);
    $long = SharedContent::order(['product_items' => array_map(fn (int $i) => ['product_retailer_id' => 'P'.$i, 'quantity' => 1, 'item_price' => 1, 'currency' => 'MXN'], range(1, 53))]);
    expect($mixed)->not->toHaveKey('total')->and($noPrice)->not->toHaveKey('total')->and($noPrice['items'][1])->toBe(['id' => 'B', 'qty' => 1])
        ->and($long['items'])->toHaveCount(50)->and($long['more'])->toBe(3)->and($long['total'])->toBe('53.00')
        ->and(SharedContent::order(null))->toBeNull()->and(SharedContent::order(['product_items' => 'x']))->toBeNull();

    $empty = $this->waIn('wamid.ORD3', ['type' => 'order', 'order' => ['catalog_id' => '1', 'product_items' => []]]);
    expect($empty->payload['type'])->toBe('order')->and($empty->payload)->not->toHaveKey('order');
});

it('el evento dice que fue un pedido, sin decir qué pidió', function () {
    waOrder($this, 'wamid.ORD4', [['P-1', 2, 45000]]);

    $rows = $this->chRows($this->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'whatsapp.inbound'");
    expect($rows)->toHaveCount(1)->and($rows[0]['p'])->toContain('"type":"order"')->not->toContain('P-1')->not->toContain('45000');
});

it('la IA sigue la venta con el pedido: lo lee, sabe que falta comprobar y puede decir el total', function () {
    Queue::fake();
    $dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    ($this->product)('101', 'Producto uno', 'P-1');
    $this->in(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $message = waOrder($this, 'wamid.ORD5', [['P-1', 2, 45000]]);
    $chat = $this->chatOf($this->wa);
    $chat->forceFill(['ai_mode' => 'auto'])->save();
    $fake = FakeAiGateway::install()->reply('¡Gracias por tu pedido! Suma $90.000. ¿A qué ciudad te lo enviamos?');

    $this->in(fn () => app(ConversationAgent::class)->onInbound($chat->fresh(), $message));

    $turn = $this->in(fn () => AgentTurn::query()->where('inbound_message_id', $message->id)->firstOrFail());
    $sent = json_encode($fake->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($turn->status)->toBe('replied')->and($turn->handoff_reason)->toBeNull()
        ->and($sent)->toContain('[Hizo un pedido desde el catálogo de WhatsApp: 2 × Producto uno')->toContain('Todavía no es una compra')
        ->and($dispatcher->dispatched[0]->context['text'])->toContain('$90.000');
});
