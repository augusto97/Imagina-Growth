<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Confirmar pago» en el chat (0.32.0, revisión de módulos C4): quien atiende el chat da por pagado el pedido en espera
 * del cliente; el sitio lo pasa a «procesando» con `order.mark_paid` (api-connector.md §6), queda la nota en el pedido,
 * el evento en la historia del chat, la auditoría y, si se pide, «Recibimos tu pago» una sola vez. Con un plugin anterior
 * a la 0.1.11 el botón lo dice en lugar de fallar.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => $this->site->forceFill(['plugin_version' => '0.1.11'])->save());
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->commands = [];
    $this->siteReply = ['ok' => true, 'data' => ['order_id' => '1055', 'number' => '1055', 'status' => 'processing', 'status_label' => 'Procesando',
        'paid_at' => '2026-12-10T15:00:00+00:00', 'already' => false]];
    Http::fake([
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
        'tienda.co/wp-json/*' => function (HttpRequest $r) {
            $this->commands[] = json_decode($r->body(), true);

            return Http::response($this->siteReply, ($this->siteReply['ok'] ?? false) === true ? 200 : 409);
        },
    ]);
    cpoInbound($this, 'wamid.P1', 'Ya te hice la transferencia');
    $this->chat = cpoChat($this);
    $this->order = cpoOrder($this);
});

function cpoInbound($test, string $id, string $text)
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

function cpoChat($test): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)->latest('created_at')->firstOrFail());
}

/** @param array<string, mixed> $attrs */
function cpoOrder($test, array $attrs = []): Order
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Order::query()->create(array_merge([
        'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => '1055', 'number' => '1055', 'contact_id' => $test->contact->id,
        'status' => 'on-hold', 'is_paid' => false, 'currency' => 'COP', 'subtotal' => '85000.00', 'total' => '85000.00', 'total_ws' => '85000.00', 'refunded' => '0.00',
        'pay_url' => 'https://tienda.co/checkout/order-pay/1055/?key=wc_order_abc',
    ], $attrs)));
}

function cpoConfirm($test, array $body = [], $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/conversations/{$test->chat->publicId()}/confirm-payment",
        array_merge(['order_id' => $test->order->publicId()], $body));
}

/** @return list<Message> */
function cpoOutbound($test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->where('conversation_id', $test->chat->id)->where('direction', 'out')->orderBy('id')->get()->all());
}

it('confirma el pago: el sitio lo pasa a procesando con la nota, queda en la historia y en la auditoría y avisa al cliente una vez', function () {
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect(collect($panel->json('orders'))->firstWhere('id', $this->order->publicId()))->toMatchArray(['can_confirm' => true, 'confirm_blocked' => null]);

    $res = cpoConfirm($this, ['notify' => true])->assertOk();
    expect($res->json('data'))->toMatchArray(['status' => 'confirmed', 'order' => ['id' => $this->order->publicId(), 'number' => '1055', 'status' => 'processing']])
        ->and($res->json('data.notice'))->toMatchArray(['status' => 'queued', 'message' => null]);

    // El comando firmado lleva el ID del pedido en WooCommerce y la nota con quién lo confirmó.
    expect($this->commands)->toHaveCount(1)
        ->and($this->commands[0]['command'])->toBe('order.mark_paid')
        ->and($this->commands[0]['args']['order_id'])->toBe('1055')
        ->and($this->commands[0]['args']['note'])->toBe('Pago confirmado desde el chat por '.$this->owner->name);

    // El panel ya lo dice sin esperar al `order.paid` de la ingesta; el enlace de pago se olvida.
    $order = ($this->in)(fn () => $this->order->fresh());
    expect($order->status)->toBe('processing')->and($order->is_paid)->toBeTrue()->and($order->paid_at)->not->toBeNull()->and($order->pay_url)->toBeNull();

    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'payment_confirmed')->sole());
    expect($event->actor)->toBe($this->owner->id)->and($event->data)->toBe(['order' => $this->order->publicId(), 'number' => '1055']);
    $audit = ($this->in)(fn () => AuditLog::query()->where('action', 'inbox.payment_confirmed')->sole());
    expect($audit->user_id)->toBe($this->owner->id);

    // «Recibimos tu pago» sale como servicio, sin pausar la IA.
    $out = cpoOutbound($this);
    expect($out)->toHaveCount(1)
        ->and((string) ((array) $out[0]->payload)['text'])->toBe('¡Recibimos tu pago del pedido #1055! Ya lo estamos preparando. Gracias por tu compra.')
        ->and($out[0]->kind->value)->toBe('service')
        ->and($this->chat->fresh()->ai_hold)->toBeNull();

    // Repetir no vuelve a llamar al sitio ni a escribirle al cliente.
    cpoConfirm($this, ['notify' => true])->assertOk()->assertJsonPath('data.status', 'already')->assertJsonPath('data.notice', null);
    expect($this->commands)->toHaveCount(1)->and(cpoOutbound($this))->toHaveCount(1);
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect(collect($panel->json('orders'))->firstWhere('id', $this->order->publicId())['can_confirm'])->toBeFalse();
});

it('la historia del chat dice quién confirmó el pago de qué pedido', function () {
    cpoConfirm($this)->assertOk();
    $show = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$this->chat->publicId()}")->assertOk();
    $event = collect($show->json('events'))->firstWhere('kind', 'payment_confirmed');
    expect($event)->not->toBeNull()->and($event['data']['number'])->toBe('1055');
    // Sin «avisar», no sale ningún mensaje.
    expect(cpoOutbound($this))->toHaveCount(0);
});

it('lleva el comprobante del chat en la nota del pedido y el mensaje propio al cliente', function () {
    ($this->in)(function () {
        $in = Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'in')->firstOrFail();
        $in->payload = array_merge((array) $in->payload, ['vision' => ['status' => 'done', 'kind' => 'payment_receipt',
            'receipt' => ['amount' => '85000', 'currency' => 'COP', 'reference' => 'M123', 'date' => null, 'bank' => 'Bancolombia']]]);
        $in->save();
        ConversationEvent::record($this->ws->id, $this->chat->id, 'payment_receipt', 'ai', ['message' => $in->publicId(), 'amount' => '85000', 'currency' => 'COP']);
    });

    $res = cpoConfirm($this, ['notify' => true, 'message' => 'Listo Ana, ya vimos tu pago. ¡Gracias!'])->assertOk();
    expect($this->commands[0]['args']['note'])->toContain('comprobante:')->toContain('Bancolombia')->toContain('ref. M123')->toContain('85.000')
        ->and((string) ((array) cpoOutbound($this)[0]->payload)['text'])->toBe('Listo Ana, ya vimos tu pago. ¡Gracias!')
        ->and($res->json('data.notice.status'))->toBe('queued');
    $event = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'payment_confirmed')->sole());
    expect($event->data['receipt'])->toStartWith('msg_');
});

it('con un plugin anterior a la 0.1.11 dice que hay que actualizarlo y no llama al sitio', function () {
    ($this->in)(fn () => Site::query()->whereKey($this->site->id)->update(['plugin_version' => '0.1.10']));
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect(collect($panel->json('orders'))->firstWhere('id', $this->order->publicId()))->toMatchArray(['can_confirm' => true, 'confirm_blocked' => 'plugin_old']);

    cpoConfirm($this)->assertStatus(409)->assertJsonPath('reason', 'plugin_old')
        ->assertJsonPath('message', 'Actualiza el plugin de tienda.co a la 0.1.11 para confirmar pagos desde el chat.');
    expect($this->commands)->toBe([])->and(($this->in)(fn () => $this->order->fresh()->is_paid))->toBeFalse();
});

it('con el sitio desconectado no lo intenta', function () {
    ($this->in)(fn () => Site::query()->whereKey($this->site->id)->update(['status' => Site::STATUS_DISCONNECTED]));
    cpoConfirm($this)->assertStatus(409)->assertJsonPath('reason', 'site_off');
    expect($this->commands)->toBe([]);
});

it('solo confirma un pedido en espera de este cliente', function () {
    // De otra persona del mismo negocio: no es de este chat.
    $other = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luis']));
    $this->order = cpoOrder($this, ['external_id' => '2000', 'number' => '2000', 'contact_id' => $other->id]);
    cpoConfirm($this)->assertNotFound()->assertJsonPath('reason', 'not_found');

    // Contraentrega: se cobra al entregar.
    $this->order = cpoOrder($this, ['external_id' => '2001', 'number' => '2001', 'is_cod' => true]);
    cpoConfirm($this)->assertStatus(409)->assertJsonPath('reason', 'not_payable');

    // Cancelado: no se confirma.
    $this->order = cpoOrder($this, ['external_id' => '2002', 'number' => '2002', 'status' => 'cancelled']);
    cpoConfirm($this)->assertStatus(409)->assertJsonPath('reason', 'not_payable');

    cpoConfirm($this, ['order_id' => 'ord_NOEXISTE'])->assertNotFound();
    expect($this->commands)->toBe([]);
});

it('si la tienda no lo confirma, el pedido queda igual y se dice por qué', function () {
    $this->siteReply = ['ok' => false, 'error' => ['code' => 'not_payable', 'message' => 'El pedido está Completado: no se puede confirmar su pago']];
    cpoConfirm($this, ['notify' => true])->assertStatus(502)->assertJsonPath('reason', 'site_error')
        ->assertJsonPath('message', 'La tienda no confirmó el pago: El pedido está Completado: no se puede confirmar su pago');
    expect(($this->in)(fn () => $this->order->fresh()->status))->toBe('on-hold')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'payment_confirmed')->count()))->toBe(0)
        ->and(cpoOutbound($this))->toHaveCount(0);
});

it('con la ventana de 24 h cerrada el pago queda confirmado y el aviso dice por qué no salió', function () {
    $this->travel(26)->hours();
    $res = cpoConfirm($this, ['notify' => true])->assertOk();
    expect($res->json('data.status'))->toBe('confirmed')
        ->and($res->json('data.notice.status'))->toBe('denied')
        ->and($res->json('data.notice.message'))->toBeString()->not->toBe('')
        ->and(($this->in)(fn () => $this->order->fresh()->is_paid))->toBeTrue()
        ->and(cpoOutbound($this))->toHaveCount(0);
});

it('un agente solo confirma pagos en sus chats', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    cpoConfirm($this, [], $agent)->assertNotFound();
    expect($this->commands)->toBe([]);

    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());
    cpoConfirm($this, [], $agent)->assertOk()->assertJsonPath('data.status', 'confirmed');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    cpoConfirm($this, [], $viewer)->assertForbidden();
});
