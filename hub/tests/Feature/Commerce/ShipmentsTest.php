<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Commerce\Shipping\ShipmentFacts;
use App\Domain\Commerce\Shipping\ShipmentLink;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/*
 * Envíos (0.49.0, modulos.md M09 flujo 37 y M11): la guía llega del plugin de seguimiento de la tienda
 * (`shipment.updated`) o del estado del pedido; cada etapa se avisa una sola vez
 * (`shipment.status_changed`) con la página del envío, y el chat y el agente lo saben.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->flowWorld();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => $this->site->forceFill(['plugin_version' => '0.1.17'])->save());
    $this->order = shpOrder($this);
    $this->emitted = [];
    Event::listen(EventIngested::class, function (EventIngested $e) {
        if ($e->event === 'shipment.status_changed') {
            $this->emitted[] = (array) ($e->envelope['properties'] ?? []);
        }
    });
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/** @param array<string, mixed> $attrs */
function shpOrder($test, array $attrs = []): Order
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Order::query()->create(array_merge([
        'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => '1055', 'number' => '1055', 'contact_id' => $test->contact->id,
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'subtotal' => '85000.00', 'total' => '85000.00', 'total_ws' => '85000.00',
        'refunded' => '0.00',
    ], $attrs)));
}

/** La guía que manda el plugin de la tienda. @param array<string, mixed> $props */
function shpStore($test, array $props = [], ?CarbonImmutable $at = null): void
{
    $eventId = (string) Str::uuid7();
    $props = array_merge([
        'order_id' => '1055', 'number' => '1055', 'tracking_number' => 'SV 123456', 'carrier' => 'Servientrega',
        'tracking_url' => 'https://www.servientrega.com/rastreo?guia=SV123456', 'status' => 'shipped', 'source' => 'wc_shipment_tracking',
    ], $props);
    event(new EventIngested($test->ws->id, $test->site->id, 'shipment.updated', $eventId, $test->contact->id, [
        'schema_version' => 13, 'event_id' => $eventId, 'event' => 'shipment.updated', 'occurred_at' => ($at ?? now())->toIso8601String(),
        'source' => ['type' => 'server', 'platform' => 'woocommerce', 'site_id' => $test->site->publicId()], 'identity' => [], 'context' => [], 'properties' => $props,
    ]));
}

function shpShipment($test, ?string $orderId = null): OrderShipment
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => OrderShipment::query()->where('order_id', $orderId ?? $test->order->id)->sole());
}

it('la guía de la tienda crea el envío del pedido y avisa una sola vez por etapa', function () {
    shpStore($this);
    $shipment = shpShipment($this);
    expect($shipment->only(['status', 'source', 'carrier', 'tracking_number', 'tracking_key', 'order_number', 'contact_id']))->toBe([
        'status' => 'shipped', 'source' => 'store', 'carrier' => 'Servientrega', 'tracking_number' => 'SV 123456', 'tracking_key' => 'SV123456',
        'order_number' => '1055', 'contact_id' => $this->contact->id,
    ])->and($shipment->shipped_at)->not->toBeNull()
        ->and($this->emitted)->toHaveCount(1)
        ->and($this->emitted[0])->toMatchArray(['status' => 'shipped', 'number' => '1055', 'order_id' => '1055', 'carrier' => 'Servientrega', 'source' => 'store'])
        ->and($this->emitted[0]['tracking_page'])->toStartWith('http')->toContain('/envio/');

    // La misma guía otra vez y «en camino» no avisan de nuevo: ya se dijo que salió.
    shpStore($this);
    shpStore($this, ['status' => 'in_transit']);
    expect($this->emitted)->toHaveCount(1)->and(shpShipment($this)->status)->toBe('in_transit');

    shpStore($this, ['status' => 'out_for_delivery']);
    shpStore($this, ['status' => 'delivered']);
    // Un estado de antes no hace retroceder lo entregado.
    shpStore($this, ['status' => 'shipped']);
    $shipment = shpShipment($this);
    expect(collect($this->emitted)->pluck('status')->all())->toBe(['shipped', 'out_for_delivery', 'delivered'])
        ->and($shipment->status)->toBe('delivered')->and($shipment->delivered_at)->not->toBeNull()
        ->and(collect($shipment->events)->pluck('status')->all())->toBe(['shipped', 'in_transit', 'out_for_delivery', 'delivered'])
        ->and(array_keys($shipment->notified))->toBe(['shipped', 'out_for_delivery', 'delivered']);
});

it('no avisa sin pedido, con el pedido cerrado o con una novedad vieja', function () {
    shpStore($this, ['order_id' => '9999', 'number' => '9999', 'tracking_number' => 'SIN-PEDIDO']);
    expect(($this->in)(fn () => OrderShipment::query()->where('tracking_key', 'SIN-PEDIDO')->sole()->order_id))->toBeNull();

    $closed = shpOrder($this, ['external_id' => '2000', 'number' => '2000', 'status' => 'cancelled']);
    shpStore($this, ['order_id' => '2000', 'number' => '2000', 'tracking_number' => 'CERRADO']);
    expect(shpShipment($this, $closed->id)->status)->toBe('shipped');

    shpStore($this, ['tracking_number' => 'VIEJA'], now()->toImmutable()->subDays(3));
    expect(shpShipment($this)->status)->toBe('shipped')->and(shpShipment($this)->notified)->toBeNull()
        ->and($this->emitted)->toBe([]);

    // Y un pedido de hace más de 30 días tampoco.
    $old = shpOrder($this, ['external_id' => '3000', 'number' => '3000']);
    ($this->in)(fn () => Order::query()->whereKey($old->id)->update(['created_at' => now()->subDays(40)]));
    shpStore($this, ['order_id' => '3000', 'number' => '3000', 'tracking_number' => 'ANTIGUO']);
    expect($this->emitted)->toBe([]);
});

it('el estado del pedido dice el envío según el ajuste de «Completado»', function () {
    $this->flowEvent('order.status_changed', ['order_id' => '1055', 'from' => 'processing', 'to' => 'completed']);
    expect(($this->in)(fn () => OrderShipment::query()->count()))->toBe(0);

    $this->actingAs($this->owner)->putJson("{$this->api}/shipping/settings", ['completed_means' => 'delivered'])->assertOk()
        ->assertJsonPath('data.settings.completed_means', 'delivered');
    expect(($this->in)(fn () => AuditLog::query()->where('action', 'shipping.settings_saved')->sole()->changes))->toMatchArray(['completed_means' => 'delivered']);
    $this->flowEvent('order.status_changed', ['order_id' => '1055', 'from' => 'processing', 'to' => 'completed']);
    expect(shpShipment($this)->only(['source', 'status', 'tracking_key']))->toBe(['source' => 'status', 'status' => 'delivered', 'tracking_key' => null])
        ->and(collect($this->emitted)->pluck('status')->all())->toBe(['delivered']);

    // Los estados de los plugins de envío («wc-shipped») sirven sin ajuste.
    $other = shpOrder($this, ['external_id' => '2001', 'number' => '2001']);
    $this->flowEvent('order.status_changed', ['order_id' => '2001', 'from' => 'processing', 'to' => 'wc-shipped']);
    expect(shpShipment($this, $other->id)->status)->toBe('shipped');
    // Cuando llega la guía, la toma el mismo envío: no hay dos.
    shpStore($this, ['order_id' => '2001', 'number' => '2001', 'tracking_number' => 'G2001', 'status' => 'in_transit']);
    expect(shpShipment($this, $other->id)->only(['source', 'tracking_key', 'status']))->toBe(['source' => 'store', 'tracking_key' => 'G2001', 'status' => 'in_transit']);
    // Con la guía, un estado del pedido solo cuenta para la entrega.
    $this->flowEvent('order.status_changed', ['order_id' => '2001', 'from' => 'wc-shipped', 'to' => 'wc-shipped']);
    expect(shpShipment($this, $other->id)->status)->toBe('in_transit');
});

it('la página del envío con el enlace firmado y nada con un enlace dañado', function () {
    shpStore($this);
    shpStore($this, ['status' => 'exception', 'detail' => 'Dirección incompleta']);
    $url = ShipmentLink::url(shpShipment($this));
    $this->get(parse_url($url, PHP_URL_PATH))->assertOk()
        ->assertSee('Con novedad')->assertSee('Servientrega')->assertSee('SV 123456')->assertSee('Dirección incompleta')->assertSee('1055')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->get('/envio/'.str_repeat('a', 40))->assertNotFound();
});

it('la pantalla: cifras de 30 días, el flujo y quién puede cambiar', function () {
    shpStore($this);
    shpStore($this, ['order_id' => '9999', 'number' => '9999', 'tracking_number' => 'SUELTO']);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->getJson("{$this->api}/shipping")->assertOk()
        ->assertJsonPath('data.settings.completed_means', 'none')
        ->assertJsonPath('data.stats.total', 2)
        ->assertJsonPath('data.stats.by_status.shipped', 2)
        ->assertJsonPath('data.stats.notified', 1)
        ->assertJsonPath('data.stats.unmatched', 1)
        ->assertJsonPath('data.stats.by_source.store', 2)
        ->assertJsonPath('data.flow', null)
        ->assertJsonPath('data.stats.by_source', ['store' => 2, 'status' => 0]);
    $this->actingAs($viewer)->putJson("{$this->api}/shipping/settings", ['completed_means' => 'shipped'])->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$this->api}/shipping/settings", ['completed_means' => 'mañana'])->assertUnprocessable();

    ($this->in)(fn () => app(CreateFlowFromLibrary::class)->handle('shipment_updates', true));
    $this->actingAs($this->owner)->getJson("{$this->api}/shipping")->assertOk()->assertJsonPath('data.flow.status', 'active');
});

it('el flujo 37 manda el WhatsApp de la etapa con el enlace para seguirlo', function () {
    $fake = FakeMessageDispatcher::install();
    ($this->in)(fn () => app(CreateFlowFromLibrary::class)->handle('shipment_updates', true));
    shpStore($this, ['status' => 'out_for_delivery']);
    $this->artisan('igr:flows:tick')->assertSuccessful();

    expect($fake->dispatched)->toHaveCount(1);
    $message = $fake->dispatched[0];
    expect($message->kind->value)->toBe('utility')
        ->and($message->context['envio'])->toMatchArray(['estado' => 'En reparto', 'transportadora' => 'Servientrega', 'guia' => 'SV 123456',
            'url_transportadora' => 'https://www.servientrega.com/rastreo?guia=SV123456'])
        ->and($message->context['envio']['url'])->toContain('/envio/')
        ->and($message->context['pedido']['numero'])->toBe('1055');
});

it('el chat muestra el envío del pedido y el agente lo sabe', function () {
    shpStore($this, ['status' => 'exception', 'detail' => 'Nadie en casa']);
    $account = ($this->in)(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $account->id, 'status' => 'open', 'last_inbound_at' => now()]));
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}/panel")->assertOk();
    $order = collect($panel->json('orders'))->firstWhere('id', $this->order->publicId());
    expect($order['shipment'])->toMatchArray(['status' => 'exception', 'status_label' => 'Con novedad', 'carrier' => 'Servientrega',
        'tracking_number' => 'SV 123456', 'detail' => 'Nadie en casa', 'carrier_url' => 'https://www.servientrega.com/rastreo?guia=SV123456'])
        ->and($order['shipment']['tracking_page'])->toContain('/envio/');

    $facts = ShipmentFacts::forOrderNumber($this->ws->id, $this->site->id, '1055');
    expect($facts['status_label'])->toBe('Con novedad')
        ->and(ShipmentFacts::forOrderNumber($this->ws->id, $this->site->id, '1056'))->toBeNull();
});

it('con numeración propia, el número de una persona no trae el envío del pedido de otra que tiene ese ID (0.78.0)', function () {
    shpOrder($this, ['external_id' => '1005', 'number' => '2001']);
    shpStore($this, ['order_id' => '1005', 'number' => '2001']);

    expect(ShipmentFacts::forOrderNumber($this->ws->id, $this->site->id, '1005'))->toBeNull()
        ->and(ShipmentFacts::forOrderNumber($this->ws->id, $this->site->id, '2001'))->not->toBeNull();

    // Un envío anterior sin número guardado sí se busca por el ID de la tienda.
    OrderShipment::withoutWorkspaceScope()->where('order_external_id', '1005')->update(['order_number' => null]);
    expect(ShipmentFacts::forOrderNumber($this->ws->id, $this->site->id, '1005'))->not->toBeNull();
});

it('privacidad: se exporta, se borra y sigue a la persona al fusionar', function () {
    shpStore($this);
    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['shipments'])->toHaveCount(1)
        ->and($export['shipments'][0])->toMatchArray(['order_number' => '1055', 'carrier' => 'Servientrega', 'tracking_number' => 'SV 123456', 'status' => 'shipped', 'source' => 'store']);

    $loser = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana dup']));
    ($this->in)(fn () => OrderShipment::query()->update(['contact_id' => $loser->id]));
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact, $loser, 'manual'));
    expect(shpShipment($this)->contact_id)->toBe($this->contact->id);

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    expect($counts['order_shipments'])->toBe(1)->and(($this->in)(fn () => OrderShipment::query()->count()))->toBe(0);
});
