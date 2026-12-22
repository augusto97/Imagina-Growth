<?php

use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * El cupón y el enlace de pago que salen del chat (0.78.0): no se crean en la tienda si el mensaje no puede salir, y si
 * falla después, reintentar usa el mismo en vez de crear otro.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->connectedSite($this->ws);
    $this->commands = [];
    Http::fake(['tienda.co/wp-json/*' => function (HttpRequest $r) {
        $body = json_decode($r->body(), true);
        $this->commands[] = $body['command'];

        return Http::response(['ok' => true, 'data' => match ($body['command']) {
            'product.lookup' => ['products' => [['id' => '90', 'name' => 'Asesoría', 'price' => '80000.00', 'stock_status' => 'instock', 'needs_shipping' => false, 'variations' => []]]],
            'order.create_payment_link' => ['order_id' => '991', 'url' => 'https://tienda.co/checkout/order-pay/'.(990 + count($this->commands)).'/'],
            'coupon.create' => ['coupon_id' => 55, 'code' => $body['args']['code']],
            default => [],
        }]);
    }]);
    $this->chat = fn (int $hoursAgo): Conversation => app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'opened_at' => now(),
        'last_inbound_at' => now()->subHours($hoursAgo), 'window_expires_at' => now()->subHours($hoursAgo)->addDay(), 'last_message_at' => now(),
    ]));
    $this->send = fn (Conversation $c, array $body) => $this->actingAs($this->owner)
        ->postJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}/messages", $body + ['client_id' => (string) Str::uuid()]);
    $this->coupons = fn (): int => DB::table('coupons_issued')->where('workspace_id', $this->ws->id)->count();
});

it('con la ventana cerrada no deja un cupón ni un pedido creados en la tienda', function () {
    $c = ($this->chat)(30);
    ($this->send)($c, ['type' => 'coupon', 'kind' => 'percent', 'amount' => 10])->assertUnprocessable()->assertJson(['reason' => 'outside_24h_window', 'text' => null]);
    ($this->send)($c, ['type' => 'payment_link', 'items' => [['product_id' => '90', 'qty' => 1]]])->assertUnprocessable();
    expect(($this->coupons)())->toBe(0)->and($this->commands)->toBe([]);
});

it('si el mensaje falla después de crearlo, responde con el código y reintentar no crea otro', function () {
    $c = ($this->chat)(1);
    $fails = true;
    FakeMessageDispatcher::install()->respondWith(function () use (&$fails) {
        return $fails ? DispatchResult::denied('template_error') : null;
    });
    foreach ([['type' => 'coupon', 'kind' => 'percent', 'amount' => 10], ['type' => 'payment_link', 'items' => [['product_id' => '90', 'qty' => 1]]]] as $offer) {
        $fails = true;
        $offer['client_id'] = (string) Str::uuid();
        $text = ($this->send)($c, $offer)->assertUnprocessable()->json('text');
        expect($text)->toMatch('/CHAT-[A-Z0-9]+|order-pay\/\d+/');
        $fails = false;
        expect(($this->send)($c, $offer)->assertCreated()->json('text'))->toBe($text);
    }
    expect(($this->coupons)())->toBe(1)
        ->and(array_count_values($this->commands)['order.create_payment_link'])->toBe(1);
});

it('reenviar un archivo que sí había salido no lo repite aunque ya no esté en la espera', function () {
    $c = ($this->chat)(1);
    $id = (string) Str::uuid();
    app(CurrentWorkspace::class)->run($this->ws, fn () => DB::table('messages')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'conversation_id' => $c->id,
        'channel' => 'whatsapp', 'kind' => 'service', 'direction' => 'out', 'source_type' => 'inbox', 'status' => 'sent', 'idempotency_key' => 'inbox:'.$c->id.':'.$id,
        'created_at' => now(), 'updated_at' => now(),
    ]));
    ($this->send)($c, ['type' => 'media', 'upload_id' => 'up_no_existe', 'client_id' => $id])->assertOk()->assertJson(['status' => 'duplicate']);
});

/*
 * El envío dentro del enlace de pago (0.80.0): la tarifa y el total son los que calcula la tienda.
 */
function shippingStore($test, string $plugin = '0.1.28', ?array $refuse = null): void
{
    $test->args = [];
    DB::table('sites')->where('workspace_id', $test->ws->id)->update(['plugin_version' => $plugin]);
    Http::swap(new Factory);
    Http::fake(['tienda.co/wp-json/*' => function (HttpRequest $r) use ($test, $refuse) {
        $body = json_decode($r->body(), true);
        $test->commands[] = $body['command'];
        $test->args[$body['command']] = $body['args'];
        if ($refuse !== null && $body['command'] === 'order.create_payment_link') {
            return Http::response(['ok' => false, 'error' => $refuse], 409);
        }

        return Http::response(['ok' => true, 'data' => match ($body['command']) {
            'product.lookup' => ['products' => [['id' => '88', 'name' => 'Pintura', 'price' => '150000.00', 'stock_status' => 'instock', 'needs_shipping' => true, 'variations' => []]]],
            'shipping.quote' => ['needs_shipping' => true, 'currency' => 'COP', 'country' => 'CO', 'state' => 'CO-CAL', 'missing' => [], 'states' => [['code' => 'CO-CAL', 'name' => 'Caldas']],
                'rates' => [['id' => 'flat_rate:3', 'label' => 'Transportadora', 'cost' => '12000.00', 'total' => '162000.00']]],
            'order.create_payment_link' => ['order_id' => '991', 'url' => 'https://tienda.co/checkout/order-pay/991/', 'total' => '162000.00', 'items_total' => '150000.00',
                'shipping_total' => '12000.00', 'shipping_label' => 'Transportadora', 'currency' => 'COP'],
            default => [],
        }]);
    }]);
}

it('cotiza el envío con la tienda, empezando por la ciudad que ya se sabe de la persona', function () {
    shippingStore($this);
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->contact->forceFill(['city' => 'Manizales', 'region_code' => 'Caldas', 'country' => 'CO'])->save());
    $c = ($this->chat)(1);
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}";
    $this->actingAs($this->owner)->getJson("{$url}/direct-payment?items=88")->assertOk()->assertExactJson(['direct' => false, 'shipping' => true]);
    $this->postJson("{$url}/shipping-quote", ['items' => [['product_id' => '88', 'qty' => 1]]])->assertOk()
        ->assertJsonPath('rates.0.total', '162000.00')->assertJsonPath('address.city', 'Manizales')->assertJsonPath('address.state', 'CO-CAL');
    expect($this->args['shipping.quote']['address'])->toBe(['country' => 'CO', 'state' => 'Caldas', 'city' => 'Manizales'])
        ->and($this->commands)->not->toContain('order.create_payment_link');
    // La dirección no viaja con otros campos.
    $this->postJson("{$url}/shipping-quote", ['items' => [['product_id' => '88', 'qty' => 1]], 'address' => ['city' => 'Manizales', 'otro' => 'x']])->assertUnprocessable();
});

it('el enlace de pago con envío dice productos, envío y el total de la tienda', function () {
    shippingStore($this);
    $c = ($this->chat)(1);
    $shipping = ['address' => ['country' => 'CO', 'state' => 'CO-CAL', 'city' => 'Manizales', 'address_1' => 'Carrera 23 # 65-10'], 'rate_id' => 'flat_rate:3', 'total' => '162000.00'];
    $text = ($this->send)($c, ['type' => 'payment_link', 'items' => [['product_id' => '88', 'qty' => 1]], 'shipping' => $shipping])->assertCreated()->json('text');
    expect($text)->toContain('Productos: $150.000')->toContain('Envío (Transportadora): $12.000')->toContain('Total: $162.000')->toContain('order-pay/991')
        ->and($this->args['order.create_payment_link']['shipping'])->toEqualCanonicalizing($shipping)
        ->and($this->args['order.create_payment_link']['billing']['email'] ?? null)->toBe($this->contact->email);
    // Sin la calle no se crea nada, y sin el envío tampoco (0.75.0).
    ($this->send)($c, ['type' => 'payment_link', 'items' => [['product_id' => '88', 'qty' => 1]], 'shipping' => ['address' => ['city' => 'Manizales']] + $shipping])->assertUnprocessable();
    ($this->send)($c, ['type' => 'payment_link', 'items' => [['product_id' => '88', 'qty' => 1]]])->assertUnprocessable();
    expect(array_count_values($this->commands)['order.create_payment_link'])->toBe(1);
});

it('si el total cambió en la tienda lo dice y no manda el enlace', function () {
    shippingStore($this, refuse: ['code' => 'total_changed', 'message' => 'El total cambió']);
    ($this->send)(($this->chat)(1), ['type' => 'payment_link', 'items' => [['product_id' => '88', 'qty' => 1]],
        'shipping' => ['address' => ['city' => 'Manizales', 'address_1' => 'Carrera 23 # 65-10'], 'rate_id' => 'flat_rate:3', 'total' => '162000.00']])
        ->assertUnprocessable()->assertJsonPath('message', 'El total cambió en la tienda desde que viste las tarifas. Vuelve a verlas y confirma con el cliente.');
});

it('a un plugin anterior nunca se le manda el envío: crearía el pedido sin cobrarlo', function () {
    shippingStore($this, '0.1.27');
    $c = ($this->chat)(1);
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}";
    $this->actingAs($this->owner)->getJson("{$url}/direct-payment?items=88")->assertOk()->assertExactJson(['direct' => false, 'shipping' => false]);
    $this->postJson("{$url}/shipping-quote", ['items' => [['product_id' => '88', 'qty' => 1]]])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, '0.1.28'));
    ($this->send)($c, ['type' => 'payment_link', 'items' => [['product_id' => '88', 'qty' => 1]],
        'shipping' => ['address' => ['city' => 'Manizales', 'address_1' => 'Carrera 23 # 65-10'], 'rate_id' => 'flat_rate:3', 'total' => '162000.00']])->assertUnprocessable();
    expect($this->commands)->not->toContain('order.create_payment_link')->not->toContain('shipping.quote');
});

it('en la tienda de la demo también se cotiza el envío, sin llamar a nadie', function () {
    shippingStore($this, '0.1.27');
    $site = Site::query()->withoutGlobalScopes()->where('workspace_id', $this->ws->id)->firstOrFail();
    $site->forceFill(['settings' => ['demo' => true] + (array) $site->settings])->save();
    DB::table('products')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => '88', 'type' => 'simple', 'name' => 'Pintura', 'price' => '150000',
        'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $c = ($this->chat)(1);
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}";
    $items = [['product_id' => '88', 'qty' => 2]];
    $address = ['state' => 'Caldas', 'city' => 'Manizales', 'address_1' => 'Carrera 23 # 65-10'];
    $rate = $this->actingAs($this->owner)->postJson("{$url}/shipping-quote", ['items' => $items, 'address' => $address])->assertOk()->json('rates.0');
    expect($rate['total'])->toBe('312000.00');
    $text = ($this->send)($c, ['type' => 'payment_link', 'items' => $items, 'shipping' => ['address' => $address, 'rate_id' => $rate['id'], 'total' => $rate['total']]])->assertCreated()->json('text');
    expect($text)->toContain('Envío (Envío nacional): $12.000')->toContain('Total: $312.000')->and($this->commands)->toBe([]);
});
