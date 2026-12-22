<?php

use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\Conversation;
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
