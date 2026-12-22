<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderItem;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltySettlement;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Services\Leads\Jobs\WinLeadFromOrder;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Loyalty/LoyaltyFixtures.php';

/*
 * Lo que la tienda hace con un pedido después de venderlo (0.78.0): borrarlo o mandarlo a la papelera lo saca de las cifras,
 * restaurarlo lo devuelve, y editarlo trae el total, los productos y los datos nuevos sin repetir la venta.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    loyaltyFakeSite();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->start = CarbonImmutable::parse('2026-11-18T10:00:00-05:00');
    $this->minute = 0;
});

/** Manda un evento del pedido, cada uno un minuto más tarde. Sin `$order`, va sin foto (como un borrado). */
function storeOrder($test, string $event, array $props, ?array $order = null, string $id = '500', array $envelope = []): array
{
    $at = $test->start->addMinutes(++$test->minute)->toIso8601String();
    $props += str_starts_with($event, 'order.') && ! in_array($event, ['order.created', 'order.paid'], true) ? ['order_id' => $id] : [];
    if ($order !== null) {
        $props['order'] = array_replace($test->orderSnapshot(['order_id' => $id, 'number' => $id, 'coupons' => [], 'modified_at' => $at]), $order);
    }
    $sent = $test->envelope($test->site, $event, $props, $envelope + ['occurred_at' => $at]);
    $test->postSigned($test->site, $test->secret, [$sent]);
    $test->runWorker();

    return $sent;
}

function storeOrderOf($test, string $id = '500'): ?Order
{
    return ($test->in)(fn () => Order::query()->where('external_id', $id)->first());
}

function storeContact($test): Contact
{
    return ($test->in)(fn () => Contact::query()->whereNull('merged_into_id')->firstOrFail());
}

/** Lo vendido según la regla de Resultados (`MoneyGenerated`). */
function storeSales($test): float
{
    return (float) ($test->in)(fn () => MoneyGenerated::paidOrders($test->ws->id, $test->start->subDays(30), $test->start->addDays(30))->sum('total_ws'));
}

it('un pedido borrado en la tienda deja de contar en ventas y en la persona, y si lo restauran vuelve', function () {
    storeOrder($this, 'order.paid', [], []);
    expect(storeSales($this))->toBe(282000.0)->and(storeContact($this)->orders_count)->toBe(1)->and(storeContact($this)->lifecycle_stage)->toBe('customer');

    storeOrder($this, 'order.status_changed', ['from' => 'processing', 'to' => 'trash']);
    $order = storeOrderOf($this);
    $contact = storeContact($this);
    expect($order->status)->toBe('trash')->and($order->is_paid)->toBeFalse()->and(WinLeadFromOrder::isSale($order))->toBeFalse()->and(storeSales($this))->toBe(0.0)
        ->and($contact->orders_count)->toBe(0)->and((string) $contact->revenue_total_ws)->toBe('0.00')->and($contact->lifecycle_stage)->toBe('lead')
        ->and(collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$contact->publicId()}/orders")->assertOk()->json('data')))->toHaveCount(0);

    // Lo que venía en camino de antes de borrarlo no lo revive.
    $late = $this->envelope($this->site, 'order.updated', ['order_id' => '500', 'reason' => 'edited', 'order' => $this->orderSnapshot(['order_id' => '500', 'modified_at' => $this->start->addMinute()->toIso8601String()])], ['schema_version' => 19, 'occurred_at' => $this->start->addMinute()->toIso8601String()]);
    $this->postSigned($this->site, $this->secret, [$late]);
    $this->runWorker();
    expect(storeOrderOf($this)->status)->toBe('trash');

    // Restaurado con la foto de siempre: WooCommerce no siempre cambia la fecha del pedido.
    storeOrder($this, 'order.status_changed', ['from' => 'trash', 'to' => 'processing'], ['modified_at' => $this->start->addMinute()->toIso8601String()]);
    expect(storeOrderOf($this)->is_paid)->toBeTrue()->and(storeSales($this))->toBe(282000.0)->and(storeContact($this)->orders_count)->toBe(1);
});

it('los puntos y el cashback de un pedido borrado se quitan una vez y vuelven al restaurarlo, también si pasa dos veces', function (bool $settled) {
    loyaltyProgram($this->ws, ['wallet_rules' => ['cashback_pct' => '5']]);
    storeOrder($this, 'order.paid', [], []);
    if ($settled) {
        $due = ($this->in)(fn () => LoyaltySettlement::query()->firstOrFail()->due_at);
        $this->artisan('igr:loyalty:settle', ['--now' => $due->addMinute()->toIso8601String()])->assertSuccessful();
    }
    $summary = fn () => loyaltyIn($this->ws, fn ($ledger) => $ledger->summary(storeContact($this)->id));
    $before = $summary();
    expect($settled ? $before['points'] : $before['pending'])->toBeGreaterThan(0)->and((float) $before['wallet'] > 0)->toBe($settled);

    foreach ([1, 2] as $_) {
        storeOrder($this, 'order.status_changed', ['from' => 'processing', 'to' => 'trash']);
        storeOrder($this, 'order.status_changed', ['from' => 'processing', 'to' => 'trash']); // repetido por la revisión de la noche
        expect([$summary()['points'], $summary()['pending'], (float) $summary()['wallet']])->toBe([0, 0, 0.0]);

        storeOrder($this, 'order.status_changed', ['from' => 'trash', 'to' => 'processing'], []);
        expect([$summary()['points'], $summary()['pending'], $summary()['wallet']])->toBe([$before['points'], $before['pending'], $before['wallet']]);
    }
    expect(($this->in)(fn () => LedgerEntry::query()->where('reason', 'order')->where('status', 'confirmed')->count()))->toBe($settled ? 1 : 0);
})->with(['en espera' => false, 'ya confirmados' => true]);

it('editar un pedido trae el total y los productos nuevos sin repetir la venta', function () {
    storeOrder($this, 'order.paid', [], []);
    Event::fake([EventIngested::class]);
    $items = [['item_id' => '56', 'product_id' => '92', 'variation_id' => null, 'sku' => 'BR-3', 'name' => 'Brocha', 'category_ids' => ['12'], 'qty' => 1, 'unit_price' => '20000.00', 'line_total' => '20000.00']];
    storeOrder($this, 'order.updated', ['reason' => 'edited'], ['items' => $items, 'totals' => ['subtotal' => '20000.00', 'discount' => '0.00', 'shipping' => '0.00', 'tax' => '0.00', 'total' => '20000.00', 'refunded' => '0.00']], envelope: ['schema_version' => 19]);

    $order = storeOrderOf($this);
    expect((string) $order->total)->toBe('20000.00')->and($order->paid_at?->toIso8601String())->toBe('2026-11-17T23:05:00+00:00')
        ->and(($this->in)(fn () => OrderItem::query()->where('order_id', $order->id)->pluck('name')->all()))->toBe(['Brocha'])
        ->and((string) storeContact($this)->revenue_total_ws)->toBe('20000.00');
    Event::assertDispatchedTimes(EventIngested::class, 1);
    Event::assertDispatched(EventIngested::class, fn (EventIngested $e) => $e->event === 'order.updated');
});

it('un pedido cuyo aviso se perdió entra con la revisión de la noche y cierra su carrito', function () {
    storeOrder($this, 'cart.updated', ['cart_token' => 'c_perdido', 'items' => [['product_id' => '88', 'qty' => 1]], 'subtotal' => '150000.00', 'coupons' => [], 'currency' => 'COP'], envelope: ['identity' => ['email' => 'ana@ejemplo.com']]);
    storeOrder($this, 'order.updated', ['reason' => 'review'], ['cart_token' => 'c_perdido'], envelope: ['schema_version' => 19]);
    expect(storeOrderOf($this)->is_paid)->toBeTrue()->and(storeContact($this)->orders_count)->toBe(1)
        ->and(($this->in)(fn () => Cart::query()->sole()->status))->toBe('converted');
});

it('el teléfono corregido en el pedido se corrige en la persona, si salió de ese pedido', function (bool $wrote, string $expected) {
    storeOrder($this, 'order.paid', [], []);
    $contact = storeContact($this);
    if ($wrote) {
        ($this->in)(fn () => DB::table('conversations')->insert(['id' => strtoupper((string) str()->ulid()), 'workspace_id' => $this->ws->id, 'channel_account_id' => strtoupper((string) str()->ulid()), 'contact_id' => $contact->id, 'last_inbound_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    }
    $billing = ['phone' => '300 123 9999'] + $this->orderSnapshot()['billing'];
    storeOrder($this, 'order.updated', ['reason' => 'edited'], ['billing' => $billing], envelope: ['schema_version' => 19]);

    expect(storeContact($this)->id)->toBe($contact->id)->and(storeContact($this)->phone)->toBe($expected)->and(storeOrderOf($this)->contact_id)->toBe($contact->id);
})->with([[false, '+573001239999'], [true, '+573001234567']]);

it('un pedido solo con teléfono sigue siendo de la misma persona al corregirlo', function () {
    $billing = fn (string $phone) => ['email' => '', 'phone' => $phone] + $this->orderSnapshot()['billing'];
    storeOrder($this, 'order.paid', [], ['billing' => $billing('3001234567'), 'customer_ref' => null]);
    storeOrder($this, 'order.updated', ['reason' => 'edited'], ['billing' => $billing('3001239999'), 'customer_ref' => null], envelope: ['schema_version' => 19]);
    expect(($this->in)(fn () => Contact::query()->count()))->toBe(1)->and(storeContact($this)->phone)->toBe('+573001239999')->and(storeContact($this)->orders_count)->toBe(1);
});

it('volver a mandar el pedido de una persona que pidió borrar sus datos no la vuelve a crear', function () {
    storeOrder($this, 'order.paid', [], []);
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, storeContact($this)));
    storeOrder($this, 'order.updated', ['reason' => 'review'], ['totals' => ['subtotal' => '1000.00', 'discount' => '0.00', 'shipping' => '0.00', 'tax' => '0.00', 'total' => '1000.00', 'refunded' => '0.00']], envelope: ['schema_version' => 19]);
    expect(($this->in)(fn () => Contact::query()->count()))->toBe(0)->and((string) storeOrderOf($this)->total)->toBe('1000.00')->and(storeOrderOf($this)->contact_id)->toBeNull();
});

it('un cambio de estado o una edición no revierte la baja que la persona pidió después de comprar', function () {
    $consents = ['consents' => ['email_marketing' => true, 'whatsapp_marketing' => true, 'text_version' => 'v3']];
    storeOrder($this, 'order.paid', [], $consents);
    $contact = storeContact($this);
    $status = fn () => DB::table('contact_consents')->where('contact_id', $contact->id)->where('channel', 'whatsapp')->where('purpose', 'marketing')->value('status');
    expect($status())->toBe('granted');
    DB::table('contact_consents')->where('contact_id', $contact->id)->update(['status' => 'revoked', 'revoked_at' => $this->start->addMinutes(2)->utc()]);
    $this->minute = 5;
    storeOrder($this, 'order.status_changed', ['from' => 'processing', 'to' => 'completed'], $consents + ['status' => 'completed']);
    storeOrder($this, 'order.updated', ['reason' => 'edited'], $consents + ['status' => 'completed', 'number' => 'A-500'], envelope: ['schema_version' => 19]);
    expect($status())->toBe('revoked')->and(storeOrderOf($this)->number)->toBe('A-500');
});
