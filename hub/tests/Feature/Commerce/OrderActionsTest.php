<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Pedidos desde el chat (0.48.0, modulos.md M11): cancelar, cambiar la dirección o pasar la contraentrega a pago
 * anticipado. Quien atiende (o el agente, o la plantilla de la contraentrega) pide; al cliente le llega una pregunta con
 * dos botones; solo con «Sí» el sitio lo hace con su comando firmado (api-connector.md §6). Si la tienda no puede, el
 * cliente lo sabe y el equipo recibe el aviso con el chat esperando.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => $this->site->forceFill(['plugin_version' => '0.1.16'])->save());
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->commands = [];
    $this->replies = [];
    $this->graph = [];
    Http::fake([
        'graph.test/*' => function (HttpRequest $r) {
            $this->graph[] = $r->body();

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
        },
        'tienda.co/wp-json/*' => function (HttpRequest $r) {
            $body = json_decode($r->body(), true);
            $this->commands[] = $body;
            [$status, $reply] = $this->replies[$body['command']] ?? [200, ['ok' => true, 'data' => []]];

            return Http::response($reply, $status);
        },
    ]);
    oacWebhook($this, ['type' => 'text', 'text' => ['body' => 'Hola, ¿cómo va mi pedido?']], 'wamid.IN1');
    $this->chat = app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->where('contact_id', $this->contact->id)->latest('created_at')->firstOrFail());
    $this->order = oacOrder($this);
});

/** @param array<string, mixed> $message */
function oacWebhook($test, array $message, ?string $id = null)
{
    $message = array_merge(['id' => $id ?? 'wamid.'.Str::random(10), 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()], $message);
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [$message],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** El cliente toca un botón (con el mensaje al que responde, si se da). */
function oacTap($test, string $buttonId, string $title = 'Sí', ?string $context = null): void
{
    oacWebhook($test, array_filter(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $buttonId, 'title' => $title]],
        'context' => $context !== null ? ['from' => '573000000000', 'id' => $context] : null]));
}

/** @param array<string, mixed> $attrs */
function oacOrder($test, array $attrs = []): Order
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Order::query()->create(array_merge([
        'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => '1055', 'number' => '1055', 'contact_id' => $test->contact->id,
        'status' => 'processing', 'is_paid' => false, 'is_cod' => true, 'currency' => 'COP', 'subtotal' => '85000.00', 'total' => '85000.00', 'total_ws' => '85000.00',
        'refunded' => '0.00', 'created_at' => now(), 'updated_at' => now(),
    ], $attrs)));
}

function oacAsk($test, string $kind, array $extra = [], $user = null, ?Order $order = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/conversations/{$test->chat->publicId()}/order-actions",
        array_merge(['order_id' => ($order ?? $test->order)->publicId(), 'kind' => $kind], $extra));
}

function oacAction($test): OrderAction
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => OrderAction::query()->latest('created_at')->latest('id')->firstOrFail());
}

/** @return list<string> */
function oacSaid($test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->where('conversation_id', $test->chat->id)->where('direction', 'out')
        ->orderBy('id')->get()->map(fn (Message $m) => (string) (((array) $m->payload)['text'] ?? ''))->all());
}

/** @return list<string> */
function oacStatuses($test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ConversationEvent::query()->where('conversation_id', $test->chat->id)->where('kind', 'order_action')
        ->orderBy('id')->get()->map(fn ($e) => $e->data['kind'].':'.$e->data['status'])->all());
}

function oacPanelOrder($test): array
{
    $panel = $test->actingAs($test->owner)->getJson("{$test->api}/conversations/{$test->chat->publicId()}/panel")->assertOk();

    return collect($panel->json('orders'))->firstWhere('id', $test->order->publicId());
}

it('cancelar: el equipo pregunta con dos botones, el cliente toca «Sí» y la tienda lo cancela una sola vez', function () {
    expect(oacPanelOrder($this))->toMatchArray(['actions' => ['cancel' => null, 'address' => null, 'prepay' => null], 'open_action' => null]);

    $res = oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    expect($res->json('data'))->toMatchArray(['id' => $action->publicId(), 'kind' => 'cancel', 'status' => 'asked', 'requested_by' => 'team'])
        ->and($this->commands)->toBe([]);
    // La pregunta sale con los dos botones y su ID; la tienda todavía no cambia.
    expect(collect($this->graph)->last())->toContain('oac:'.$action->publicId().':y')->toContain('oac:'.$action->publicId().':n')
        ->and(oacSaid($this)[0])->toContain('¿Confirmas que cancelemos tu pedido #1055?');
    expect(oacPanelOrder($this)['open_action'])->toMatchArray(['id' => $action->publicId(), 'status' => 'asked']);
    // Una sola pregunta abierta por pedido y tipo.
    oacAsk($this, 'cancel')->assertStatus(409)->assertJsonPath('reason', 'open');

    $this->replies['order.cancel'] = [200, ['ok' => true, 'data' => ['order_id' => '1055', 'number' => '1055', 'status' => 'cancelled', 'status_label' => 'Cancelado', 'already' => false]]];
    oacTap($this, 'oac:'.$action->publicId().':y', 'Sí, cancelar');
    expect($this->commands)->toHaveCount(1)
        ->and($this->commands[0]['command'])->toBe('order.cancel')
        ->and($this->commands[0]['args']['order_id'])->toBe('1055')
        ->and($this->commands[0]['args']['reason'])->toBe('Confirmado por el cliente en el chat (lo pidió el equipo).');
    $action = $action->fresh();
    expect($action->status)->toBe('done')->and($action->answered_at)->not->toBeNull()
        ->and(($this->in)(fn () => $this->order->fresh()->status))->toBe('cancelled')
        ->and(collect(oacSaid($this))->last())->toBe('Listo, cancelamos tu pedido #1055. Si quieres pedir de nuevo, aquí estamos.')
        ->and(oacStatuses($this))->toBe(['cancel:asked', 'cancel:done']);
    expect(($this->in)(fn () => AuditLog::query()->where('action', 'order.action_requested')->sole()->user_id))->toBe($this->owner->id)
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'order.action_done')->count()))->toBe(1);

    // Tocar otra vez no vuelve a llamar a la tienda.
    oacTap($this, 'oac:'.$action->publicId().':y', 'Sí, cancelar');
    expect($this->commands)->toHaveCount(1)->and(oacPanelOrder($this)['actions']['cancel'])->toBe('status');
});

it('«No» deja el pedido como estaba', function () {
    oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    oacTap($this, 'oac:'.$action->publicId().':n', 'No, mantenerlo');
    expect($this->commands)->toBe([])->and($action->fresh()->status)->toBe('declined')
        ->and(collect(oacSaid($this))->last())->toBe('Listo, no cambiamos nada de tu pedido #1055.')
        ->and(oacStatuses($this))->toBe(['cancel:asked', 'cancel:declined']);
});

it('cambiar la dirección: pide la ciudad, la pregunta trae la dirección nueva y la tienda la cambia', function () {
    oacAsk($this, 'address', ['address' => ['address_1' => 'Cra 23 #65-10']])->assertUnprocessable();
    oacAsk($this, 'address', ['address' => ['address_1' => 'Cra', 'city' => 'Manizales']])->assertUnprocessable()->assertJsonPath('reason', 'address');

    oacAsk($this, 'address', ['address' => ['address_1' => ' Cra 23  #65-10 ', 'address_2' => 'Apto 301', 'city' => 'Manizales', 'state' => 'Caldas']])->assertCreated();
    $action = oacAction($this);
    expect(oacSaid($this)[0])->toContain('Cra 23 #65-10, Apto 301, Manizales, Caldas');
    // La dirección va cifrada en la base de datos.
    expect((string) DB::table('order_actions')->where('id', $action->id)->value('payload'))->not->toContain('Manizales');

    $this->replies['order.update_address'] = [200, ['ok' => true, 'data' => ['order_id' => '1055', 'number' => '1055', 'address' => 'Cra 23 #65-10, Manizales', 'changed' => true]]];
    oacTap($this, 'oac:'.$action->publicId().':y', 'Sí, cambiarla');
    expect($this->commands[0]['command'])->toBe('order.update_address')
        ->and($this->commands[0]['args']['address'])->toBe(['address_1' => 'Cra 23 #65-10', 'address_2' => 'Apto 301', 'city' => 'Manizales', 'state' => 'Caldas'])
        ->and(collect(oacSaid($this))->last())->toBe('Listo, tu pedido #1055 llegará a: Cra 23 #65-10, Apto 301, Manizales, Caldas');
    // Al terminar, la dirección se borra de la acción.
    expect($action->fresh()->status)->toBe('done')->and($action->fresh()->payload)->toBeNull();
});

it('pago anticipado: el descuento del negocio, el enlace de la tienda y se cierra al pagar', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/orders", ['prepay' => ['enabled' => true, 'discount_type' => 'percent', 'discount_value' => 10, 'hours' => 12], 'cod_cancel' => true])->assertOk();
    oacAsk($this, 'prepay')->assertCreated()->assertJsonPath('data.discount', '8500.00');
    $action = oacAction($this);
    expect(oacSaid($this)[0])->toContain('Si lo pagas ahora te descontamos $8.500');

    $this->replies['order.prepay_offer'] = [200, ['ok' => true, 'data' => ['order_id' => '1055', 'number' => '1055', 'status' => 'pending',
        'url' => 'https://tienda.co/checkout/order-pay/1055/?key=wc_order_x', 'total' => '76500.00', 'discount' => '8500.00', 'currency' => 'COP', 'already' => false]]];
    oacTap($this, 'oac:'.$action->publicId().':y', 'Pagar ahora');
    expect($this->commands[0]['command'])->toBe('order.prepay_offer')
        ->and($this->commands[0]['args'])->toMatchArray(['order_id' => '1055', 'discount_type' => 'percent', 'discount_value' => '10', 'label' => 'Descuento por pagar ahora']);
    $action = $action->fresh();
    $order = ($this->in)(fn () => $this->order->fresh());
    expect($action->status)->toBe('link_sent')->and($action->expires_at->toIso8601String())->toBe(now()->addHours(12)->toIso8601String())
        ->and($order->pay_url)->toBe('https://tienda.co/checkout/order-pay/1055/?key=wc_order_x')->and((string) $order->total)->toBe('76500.00')
        ->and(collect(oacSaid($this))->last())->toContain('Paga tu pedido #1055 aquí')->toContain('te ahorras $8.500')->toContain('12 horas');
    expect(oacPanelOrder($this)['open_action'])->toMatchArray(['status' => 'link_sent', 'discount' => '8500.00']);
    // El enlace ya salió: no se puede retirar.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/conversations/{$this->chat->publicId()}/order-actions/{$action->publicId()}")->assertStatus(409);

    // Llega `order.paid` de la tienda: la oferta queda pagada.
    event(new EventIngested($this->ws->id, $this->site->id, 'order.paid', (string) Str::uuid(), $this->contact->id, ['properties' => ['order' => ['order_id' => '1055']]]));
    expect($action->fresh()->status)->toBe('paid')->and(oacStatuses($this))->toBe(['prepay:asked', 'prepay:link_sent', 'prepay:paid']);

    // Las cifras de Ajustes.
    $stats = $this->actingAs($this->owner)->getJson("{$this->api}/orders")->assertOk()->json('data.stats.prepay');
    expect($stats)->toMatchArray(['offered' => 1, 'accepted' => 1, 'paid' => 1, 'currency' => 'COP']);
});

it('el enlace que vence sin pago vuelve a contraentrega; si ya pagó, queda pagado', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/orders", ['prepay' => ['enabled' => false, 'discount_type' => 'percent', 'discount_value' => 5, 'hours' => 12], 'cod_cancel' => true])->assertOk();
    oacAsk($this, 'prepay')->assertCreated();
    $action = oacAction($this);
    $this->replies['order.prepay_offer'] = [200, ['ok' => true, 'data' => ['url' => 'https://tienda.co/pay/1055', 'total' => '80750.00', 'discount' => '4250.00']]];
    oacTap($this, 'oac:'.$action->publicId().':y', 'Pagar ahora');
    expect($action->fresh()->status)->toBe('link_sent');

    // Doce horas después, con la ventana de 24 horas todavía abierta para avisarle.
    $this->travel(13)->hours();
    $this->replies['order.prepay_revert'] = [200, ['ok' => true, 'data' => ['order_id' => '1055', 'status' => 'processing', 'total' => '85000.00', 'reverted' => true, 'already_paid' => false]]];
    $this->artisan('igr:orders:actions')->expectsOutputToContain('reverted=1')->assertSuccessful();
    expect(collect($this->commands)->last()['command'])->toBe('order.prepay_revert')
        ->and($action->fresh()->status)->toBe('reverted')
        ->and((string) ($this->in)(fn () => $this->order->fresh()->total))->toBe('85000.00')
        ->and(collect(oacSaid($this))->last())->toContain('venció: el pedido sigue contraentrega');

    // Otro pedido que el cliente sí pagó a última hora.
    $other = oacOrder($this, ['external_id' => '1056', 'number' => '1056']);
    $paid = ($this->in)(fn () => OrderAction::query()->create(['workspace_id' => $this->ws->id, 'order_id' => $other->id, 'contact_id' => $this->contact->id,
        'conversation_id' => $this->chat->id, 'kind' => 'prepay', 'status' => 'link_sent', 'requested_by' => 'auto', 'total' => '85000.00', 'currency' => 'COP',
        'expires_at' => now()->subHour()]));
    $this->replies['order.prepay_revert'] = [200, ['ok' => true, 'data' => ['order_id' => '1056', 'reverted' => false, 'already_paid' => true]]];
    $this->artisan('igr:orders:actions')->assertSuccessful();
    expect($paid->fresh()->status)->toBe('paid');
});

it('una pregunta sin respuesta vence en 24 horas y el toque tarde no cambia nada', function () {
    oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    $this->travel(25)->hours();
    $this->artisan('igr:orders:actions')->expectsOutputToContain('expired=1')->assertSuccessful();
    expect($action->fresh()->status)->toBe('expired');
    oacTap($this, 'oac:'.$action->publicId().':y', 'Sí, cancelar');
    expect($this->commands)->toBe([])->and(oacStatuses($this))->toBe(['cancel:asked', 'cancel:expired']);
});

it('una pregunta que falla al vencer no deja sin vencer las demás', function () {
    oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    $bad = '00000000000000000000000001';
    DB::table('order_actions')->insert(['id' => $bad, 'expires_at' => now()->subDay()] + (array) DB::table('order_actions')->where('id', $action->id)->first());
    ConversationEvent::creating(function (ConversationEvent $e) use ($bad): void {
        throw_if(str_ends_with((string) ($e->data['action'] ?? ''), $bad), new RuntimeException('dato dañado'));
    });
    $this->travel(25)->hours();
    $this->artisan('igr:orders:actions')->expectsOutputToContain('expired=2')->assertSuccessful();
    expect($action->fresh()->status)->toBe('expired');
});

it('si la tienda no puede (ya se despachó), el cliente lo sabe y el equipo recibe el aviso con el chat esperando', function () {
    ($this->in)(fn () => $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->settings,
        ['inbox' => ['service' => ServiceLevel::normalize(['response' => ['enabled' => true, 'minutes' => 15, 'hours_only' => false]])]])])->save());
    oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    $this->replies['order.cancel'] = [409, ['ok' => false, 'error' => ['code' => 'shipped', 'message' => 'El pedido ya se despachó']]];
    Bus::fake([WatchResponseTime::class]);
    oacTap($this, 'oac:'.$action->publicId().':y', 'Sí, cancelar');
    // Desde aquí espera a una persona: también cuenta el tiempo máximo de respuesta (0.88.0).
    Bus::assertDispatched(WatchResponseTime::class, fn (WatchResponseTime $j) => $j->since === $this->chat->fresh()->awaiting_since->getTimestamp());
    expect($action->fresh()->status)->toBe('failed')->and($action->fresh()->reason)->toBe('shipped')
        ->and(collect(oacSaid($this))->last())->toBe('No pudimos hacerlo desde aquí con tu pedido #1055. Alguien del equipo te escribe enseguida.')
        ->and($this->chat->fresh()->awaiting_since)->not->toBeNull()
        ->and(($this->in)(fn () => $this->order->fresh()->status))->toBe('processing');
    $notice = Notice::query()->withoutGlobalScopes()->where('kind', 'order.action_failed')->where('user_id', $this->owner->id)->first();
    expect($notice)->not->toBeNull()->and($notice->body)->toBe('El cliente pidió cancelarlo, pero el pedido ya va despachado. Hazlo desde WooCommerce y respóndele en el chat.');
});

it('si la tienda apagó el comando en su plugin, el equipo lo sabe con un aviso claro (0.67.0, G5)', function () {
    oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    $this->replies['order.cancel'] = [403, ['ok' => false, 'error' => ['code' => 'command_disabled', 'message' => 'Este sitio apagó el comando order.cancel']]];
    oacTap($this, 'oac:'.$action->publicId().':y', 'Sí, cancelar');
    expect($action->fresh()->status)->toBe('failed')->and($action->fresh()->reason)->toBe('command_disabled')
        ->and(($this->in)(fn () => $this->order->fresh()->status))->toBe('processing');
    $notice = Notice::query()->withoutGlobalScopes()->where('kind', 'order.action_failed')->where('user_id', $this->owner->id)->first();
    expect($notice?->body)->toBe('El cliente pidió cancelarlo, pero la tienda apagó esta acción en su plugin de Imagina Growth. Hazlo desde WooCommerce y respóndele en el chat.');
});

it('no deja pedir lo que no se puede y lo explica en el panel', function () {
    // Un plugin anterior a la 0.1.16.
    ($this->in)(fn () => $this->site->forceFill(['plugin_version' => '0.1.15'])->save());
    expect(oacPanelOrder($this)['actions'])->toBe(['cancel' => 'plugin_old', 'address' => 'plugin_old', 'prepay' => 'plugin_old']);
    oacAsk($this, 'cancel')->assertUnprocessable()->assertJsonPath('reason', 'plugin_old');
    ($this->in)(fn () => $this->site->forceFill(['plugin_version' => '0.1.16'])->save());

    // Pagado por una pasarela: cancelar no (devolver el dinero en WooCommerce) y sin pago anticipado.
    ($this->in)(fn () => $this->order->forceFill(['is_cod' => false, 'is_paid' => true, 'paid_at' => now()])->save());
    expect(oacPanelOrder($this)['actions'])->toBe(['cancel' => 'paid', 'address' => null]);
    oacAsk($this, 'prepay')->assertUnprocessable()->assertJsonPath('reason', 'not_cod');

    // Completado: ya no se cambia.
    ($this->in)(fn () => $this->order->forceFill(['status' => 'completed'])->save());
    oacAsk($this, 'address', ['address' => ['address_1' => 'Cra 23 #65-10', 'city' => 'Manizales']])->assertUnprocessable()->assertJsonPath('reason', 'status');
    expect($this->graph)->toHaveCount(0);

    // Con el plugin viejo, un pedido ya entregado sigue diciendo que no se cambia: actualizar no lo arregla (0.84.0).
    ($this->in)(fn () => $this->site->forceFill(['plugin_version' => '0.1.15'])->save());
    expect(oacPanelOrder($this)['actions'])->toBe(['cancel' => 'status', 'address' => 'status']);
});

it('con la ventana de 24 horas cerrada no se puede preguntar', function () {
    $this->travel(26)->hours();
    oacAsk($this, 'cancel')->assertUnprocessable()->assertJsonPath('reason', 'window');
    expect(oacAction($this)->status)->toBe('failed')->and(oacPanelOrder($this)['open_action'])->toBeNull();
});

it('retirar una pregunta: queda retirada y el botón ya no hace nada', function () {
    oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    $url = "{$this->api}/conversations/{$this->chat->publicId()}/order-actions/{$action->publicId()}";
    $this->actingAs($this->owner)->deleteJson($url)->assertOk()->assertJsonPath('data.status', 'withdrawn');
    $this->actingAs($this->owner)->deleteJson($url)->assertStatus(409)->assertJsonPath('reason', 'answered');
    oacTap($this, 'oac:'.$action->publicId().':y', 'Sí, cancelar');
    expect($this->commands)->toBe([])->and(oacStatuses($this))->toBe(['cancel:asked', 'cancel:withdrawn'])
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'order_action')->latest('id')->first()->data['number']))->toBe('1055');
});

it('«Cancelar» en la plantilla de la contraentrega cancela el pedido de ese mensaje', function () {
    // Un pedido más nuevo de la misma persona: el toque es del mensaje del pedido 1055.
    oacOrder($this, ['external_id' => '1060', 'number' => '1060', 'created_at' => now()->addMinute()]);
    $run = ($this->in)(fn () => FlowRun::query()->forceCreate(['workspace_id' => $this->ws->id, 'flow_id' => (string) Str::ulid(), 'flow_version_id' => (string) Str::ulid(),
        'contact_id' => $this->contact->id, 'status' => 'waiting', 'context' => ['props' => ['order_id' => '1055']], 'started_at' => now()]));
    ($this->in)(fn () => Message::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
        'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.TPL1', 'direction' => 'out', 'kind' => 'utility', 'source_type' => 'flow', 'status' => 'delivered',
        'idempotency_key' => "run:{$run->id}:confirm:1", 'payload' => ['text' => 'Confirma tu pedido'], 'conversation_id' => $this->chat->id]));
    $this->replies['order.cancel'] = [200, ['ok' => true, 'data' => ['status' => 'cancelled', 'already' => false]]];

    oacTap($this, 'cod_cancel', 'Cancelar pedido', 'wamid.TPL1');
    expect($this->commands)->toHaveCount(1)->and($this->commands[0]['args']['order_id'])->toBe('1055')
        ->and($this->commands[0]['args']['reason'])->toBe('Confirmado por el cliente en el chat (lo pidió la confirmación de la contraentrega).')
        ->and(oacAction($this)->only(['kind', 'status', 'requested_by']))->toBe(['kind' => 'cancel', 'status' => 'done', 'requested_by' => 'auto']);
    // El mismo toque repetido no cancela dos veces.
    oacTap($this, 'cod_cancel', 'Cancelar pedido', 'wamid.TPL1');
    expect($this->commands)->toHaveCount(1);
});

it('sin referencia, el toque de la plantilla busca la última contraentrega sin pagar; apagado en Ajustes no hace nada', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/orders", ['prepay' => ['enabled' => false, 'discount_type' => 'none', 'discount_value' => 0, 'hours' => 24], 'cod_cancel' => false])->assertOk();
    oacTap($this, 'cod_cancel', 'Cancelar pedido');
    expect($this->commands)->toBe([]);

    $this->actingAs($this->owner)->putJson("{$this->api}/orders", ['prepay' => ['enabled' => false, 'discount_type' => 'none', 'discount_value' => 0, 'hours' => 24], 'cod_cancel' => true])->assertOk();
    oacTap($this, 'cod_cancel', 'Cancelar pedido');
    expect($this->commands)->toHaveCount(1)->and($this->commands[0]['args']['order_id'])->toBe('1055');
});

it('«Confirmar» en la plantilla de la contraentrega ofrece pagar ya si el negocio lo prendió', function () {
    oacTap($this, 'cod_confirm', 'Sí, confirmo');
    expect(($this->in)(fn () => OrderAction::query()->count()))->toBe(0);

    $this->actingAs($this->owner)->putJson("{$this->api}/orders", ['prepay' => ['enabled' => true, 'discount_type' => 'fixed', 'discount_value' => 5000, 'hours' => 24], 'cod_cancel' => true])->assertOk();
    oacTap($this, 'cod_confirm', 'Sí, confirmo');
    $action = oacAction($this);
    expect($action->only(['kind', 'status', 'requested_by', 'discount']))->toBe(['kind' => 'prepay', 'status' => 'asked', 'requested_by' => 'auto', 'discount' => '5000.00'])
        ->and(collect(oacSaid($this))->last())->toContain('te descontamos $5.000');
    // La respuesta automática no cuenta como respuesta de una persona ni deja auditoría.
    expect(($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'out')->latest('id')->value('idempotency_key')))->toStartWith('auto:order:')
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'order.action_requested')->count()))->toBe(0);
    // Otro toque no ofrece dos veces.
    oacTap($this, 'cod_confirm', 'Sí, confirmo');
    expect(($this->in)(fn () => OrderAction::query()->count()))->toBe(1);
});

it('el agente con IA pide cancelar y la pregunta sale con los botones', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    ($this->in)(fn () => $this->chat->forceFill(['ai_mode' => 'auto'])->save());
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakeAiGateway::install()->callTool('request_order_change', ['order_number' => '1055', 'change' => 'cancel'])
        ->reply('Te envié la confirmación para cancelar el pedido 1055.');
    $inbound = ($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'in')->latest('id')->firstOrFail());
    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->chat->fresh(), $inbound));

    $action = oacAction($this);
    expect($action->only(['kind', 'status', 'requested_by']))->toBe(['kind' => 'cancel', 'status' => 'asked', 'requested_by' => 'ai'])
        ->and(collect($this->graph)->contains(fn ($b) => str_contains($b, 'oac:'.$action->publicId().':y')))->toBeTrue()
        ->and(($this->in)(fn () => Message::query()->where('idempotency_key', 'agent:order:'.$action->id)->exists()))->toBeTrue()
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'order.action_requested')->count()))->toBe(0);
});

it('ajustes: verlos con la bandeja, cambiarlos solo quien la administra, con el tope del descuento', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson("{$this->api}/orders")->assertOk()
        ->assertJsonPath('data.settings', ['prepay' => ['enabled' => false, 'discount_type' => 'percent', 'discount_value' => '5', 'hours' => 24], 'cod_cancel' => true])
        ->assertJsonPath('data.limits.percent_max', 30)
        ->assertJsonPath('data.plugin.version', '0.1.16');
    $body = ['prepay' => ['enabled' => true, 'discount_type' => 'percent', 'discount_value' => 12.5, 'hours' => 48], 'cod_cancel' => false];
    $this->actingAs($agent)->putJson("{$this->api}/orders", $body)->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$this->api}/orders", ['prepay' => ['discount_value' => 40] + $body['prepay']] + $body)->assertUnprocessable();
    $this->actingAs($this->owner)->putJson("{$this->api}/orders", ['prepay' => ['hours' => 1] + $body['prepay']] + $body)->assertUnprocessable();
    $this->actingAs($this->owner)->putJson("{$this->api}/orders", $body)->assertOk()
        ->assertJsonPath('data.settings', ['prepay' => ['enabled' => true, 'discount_type' => 'percent', 'discount_value' => '12.5', 'hours' => 48], 'cod_cancel' => false]);
    expect(($this->in)(fn () => AuditLog::query()->where('action', 'inbox.orders_saved')->sole()->user_id))->toBe($this->owner->id);
});

it('un agente solo pide en sus chats y nunca un pedido de otra persona', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    oacAsk($this, 'cancel', [], $agent)->assertNotFound();
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());

    $other = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Otro']));
    $foreign = oacOrder($this, ['external_id' => '2000', 'number' => '2000', 'contact_id' => $other->id]);
    oacAsk($this, 'cancel', [], $agent, $foreign)->assertNotFound()->assertJsonPath('reason', 'not_found');
    oacAsk($this, 'cancel', [], $agent)->assertCreated()->assertJsonPath('data.requested_by', 'team');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    oacAsk($this, 'address', ['address' => ['address_1' => 'Cra 23 #65-10', 'city' => 'Manizales']], $viewer)->assertForbidden();
});

it('aislamiento: otro espacio de trabajo no ve ni toca las preguntas', function () {
    oacAsk($this, 'cancel')->assertCreated();
    $action = oacAction($this);
    $stranger = $this->userWith2fa();
    $otherWs = $this->workspaceFor($stranger, 'Otra tienda');
    $this->actingAs($stranger)->deleteJson("/api/w/{$otherWs->publicId()}/inbox/conversations/{$this->chat->publicId()}/order-actions/{$action->publicId()}")->assertNotFound();
    $this->actingAs($stranger)->postJson("/api/w/{$otherWs->publicId()}/inbox/conversations/{$this->chat->publicId()}/order-actions", ['order_id' => $this->order->publicId(), 'kind' => 'cancel'])->assertNotFound();
    $this->actingAs($stranger)->getJson("/api/w/{$otherWs->publicId()}/inbox/orders")->assertOk()->assertJsonPath('data.stats.cancel.asked', 0);
    expect(app(CurrentWorkspace::class)->run($otherWs, fn () => OrderAction::query()->count()))->toBe(0)
        ->and($action->fresh()->status)->toBe('asked');
});

it('privacidad: se exporta, se borra y sigue a la persona al fusionar', function () {
    oacAsk($this, 'address', ['address' => ['address_1' => 'Cra 23 #65-10', 'city' => 'Manizales']])->assertCreated();
    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['order_actions'])->toHaveCount(1)
        ->and($export['order_actions'][0])->toMatchArray(['kind' => 'address', 'status' => 'asked', 'requested_by' => 'team'])
        ->and(json_encode($export['order_actions']))->not->toContain('Manizales');

    $loser = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana dup']));
    ($this->in)(fn () => OrderAction::query()->whereKey(oacAction($this)->id)->update(['contact_id' => $loser->id]));
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact, $loser, 'manual'));
    expect(oacAction($this)->contact_id)->toBe($this->contact->id);

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    expect($counts['order_actions'])->toBe(1)->and(($this->in)(fn () => OrderAction::query()->count()))->toBe(0);
});
