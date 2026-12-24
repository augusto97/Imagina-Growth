<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Commerce\Models\StoreSubscription;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\TemplateContext;
use App\Domain\Flows\Watches\WatchedMoments;
use Carbon\CarbonImmutable;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * Lo de la tienda que no pasa (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1): un pedido pagado que no sale y una suscripción que se va a renovar.
 * Todo entra como lo manda el plugin.
 */

beforeEach(function () {
    $this->waitingWorld(); // miércoles 18 de noviembre de 2026, 10:00 en Bogotá
    $this->shopper = ['email' => 'ana@ejemplo.com', 'phone' => '+573001234567', 'customer_ref' => 'wc:7'];
});

/** @param array<string, mixed> $envelope */
function wsoSend($test, array $envelope): void
{
    $test->postSigned($test->site, $test->secret, [$envelope])->assertSuccessful();
    $test->runWorker();
}

/** Un pedido como lo manda la tienda. */
function wsoOrder($test, string $id, array $order = [], string $event = 'order.paid'): Order
{
    $now = now()->toIso8601ZuluString();
    wsoSend($test, $test->envelope($test->site, $event, ($event === 'order.status_changed' ? ['order_id' => $id, 'from' => 'processing', 'to' => $order['status']] : []) + ['order' => $order + [
        'order_id' => $id, 'number' => $id, 'status' => 'processing', 'created_at' => $now, 'paid_at' => $now, 'modified_at' => $now, 'currency' => 'COP',
        'totals' => ['subtotal' => '80000.00', 'discount' => '0.00', 'shipping' => '10000.00', 'tax' => '0.00', 'total' => '90000.00', 'refunded' => '0.00'],
        'payment_method' => ['id' => 'wompi', 'title' => 'Tarjeta'], 'shipping_method' => ['id' => 'flat_rate', 'title' => 'Envío nacional'],
        'items' => [['item_id' => '1', 'product_id' => '55', 'name' => 'Café de origen', 'qty' => 2, 'unit_price' => '40000.00', 'line_total' => '80000.00']],
        'billing' => ['city' => 'Cali'],
    ]], ['occurred_at' => $now, 'identity' => $test->shopper]));

    return $test->inside(fn () => Order::query()->where('external_id', $id)->firstOrFail());
}

/** Una suscripción como la manda la tienda. */
function wsoSubscription($test, string $event, ?string $next, string $status = 'active', string $id = '700', string $type = 'server', ?string $at = null): StoreSubscription
{
    $at ??= now()->toIso8601ZuluString();
    wsoSend($test, $test->envelope($test->site, $event, ['subscription_id' => $id, 'status' => $status, 'next_payment_at' => $next !== null ? CarbonImmutable::parse($next, 'America/Bogota')->utc()->toIso8601ZuluString() : null,
        'total' => '89000.00', 'currency' => 'COP', 'billing_period' => 'month'], ['occurred_at' => $at, 'identity' => $test->shopper, 'source' => ['type' => $type, 'platform' => 'woocommerce', 'site_id' => $test->site->publicId()]]));

    return $test->inside(fn () => StoreSubscription::query()->where('external_id', $id)->firstOrFail());
}

it('entra el pedido que se pagó hace dos días y no ha salido, con lo que dice el pedido', function () {
    $this->waitingFlow($this->watchOf('order_not_shipped', 2, 'days'));
    $order = wsoOrder($this, '1001');

    $this->later(2860);
    expect($this->entered())->toBe([]);
    $this->later(60);

    expect($this->entered())->toBe([$order->id]);
    $run = $this->runs()[0];
    expect($run->context['props']['order'])->toMatchArray(['order_id' => '1001', 'number' => '1001', 'status' => 'processing', 'currency' => 'COP', 'coupons' => []])
        ->and($run->context['props']['order']['totals']['total'])->toBe('90000.00')
        ->and($run->context['props']['order']['payment_method'])->toMatchArray(['id' => 'wompi', 'title' => 'Tarjeta'])
        ->and($run->context['props']['order']['billing'])->toBe(['city' => 'Cali'])
        ->and($run->context['props']['order']['items'][0])->toMatchArray(['product_id' => '55', 'name' => 'Café de origen'])
        ->and($run->siteId())->toBe($this->site->id);
});

it('no espera el que ya salió, el que no se envía ni el que se devolvió', function (array $order, ?string $shipment = null) {
    $this->waitingFlow($this->watchOf('order_not_shipped', 2, 'days'));
    $saved = wsoOrder($this, '1001', $order);
    if ($shipment !== null) {
        $this->inside(fn () => OrderShipment::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'order_id' => $saved->id, 'order_external_id' => '1001', 'contact_id' => $saved->contact_id,
            'tracking_number' => 'G1', 'status' => $shipment, 'source' => 'store']));
    }

    $this->later(2940);

    expect($this->entered())->toBe($shipment === 'created' ? [$saved->id] : []);
})->with([
    'despachado por la transportadora' => [[], 'shipped'],
    'solo tiene la guía hecha: sigue en la bodega' => [[], 'created'],
    'completado' => [['status' => 'completed']],
    'en un estado de envío de la tienda' => [['status' => 'shipped']],
    'cancelado' => [['status' => 'cancelled']],
    'devuelto completo' => [['totals' => ['subtotal' => '80000.00', 'discount' => '0.00', 'shipping' => '10000.00', 'tax' => '0.00', 'total' => '90000.00', 'refunded' => '90000.00']]],
    'un curso: no tiene envío' => [['shipping_method' => null]],
    'lo recogen en el local' => [['shipping_method' => ['id' => 'local_pickup', 'title' => 'Recoger en la tienda']]],
]);

it('el de contraentrega solo cuenta si el negocio lo pide', function (bool $cod) {
    $this->waitingFlow($this->watchOf('order_not_shipped', 2, 'days', ['cod' => $cod]));
    $order = wsoOrder($this, '1001', ['paid_at' => null, 'payment_method' => ['id' => 'cod', 'title' => 'Contraentrega']], 'order.created');
    expect([$order->is_cod, $order->is_paid])->toBe([true, false]);

    $this->later(2940);

    expect($this->entered())->toBe($cod ? [$order->id] : []);
})->with([true, false]);

it('si lo despachan mientras espera, termina', function () {
    $this->waitingFlow($this->watchOf('order_not_shipped', 2, 'days'), [$this->messageStep('uno'), $this->waitStep(1, 'days'), $this->messageStep('dos')]);
    wsoOrder($this, '1001');
    $this->later(2940);
    expect($this->sent->dispatched)->toHaveCount(1);

    wsoOrder($this, '1001', ['status' => 'completed', 'created_at' => now()->subDays(2)->toIso8601ZuluString()], 'order.status_changed');
    $this->later(1500);

    [$run] = $this->runs();
    expect($this->sent->dispatched)->toHaveCount(1)->and([$run->status, $run->exit_reason])->toBe([FlowRun::EXITED, 'not_needed']);
});

it('avisa por lo menos cinco días antes de que se renueve, en horario legal', function () {
    $this->waitingFlow($this->watchOf('subscription_renews', 5, 'days'));
    $weekday = wsoSubscription($this, 'subscription.renewed', '2026-12-18 14:00:00');
    $sunday = wsoSubscription($this, 'subscription.renewed', '2026-12-18 14:00:00', id: '701');
    // Lo de la 701 cumple los cinco días un domingo: tiene que salir el sábado.
    $this->inside(fn () => StoreSubscription::query()->whereKey($sunday->id)->update(['next_payment_at' => CarbonImmutable::parse('2026-12-11 14:00:00', 'America/Bogota')->utc()]));

    $this->travelTo(CarbonImmutable::parse('2026-12-04 17:00:00', 'America/Bogota')); // viernes
    $this->later(0);
    expect($this->entered())->toBe([]);
    $this->travelTo(CarbonImmutable::parse('2026-12-05 09:00:00', 'America/Bogota')); // sábado
    $this->later(0);
    expect($this->entered())->toBe([$sunday->id]);

    // La otra cumple los cinco días el domingo 13 a las 2 de la tarde.
    $this->travelTo(CarbonImmutable::parse('2026-12-11 17:00:00', 'America/Bogota'));
    $this->later(0);
    expect($this->entered())->toBe([$sunday->id]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Bogota'));
    $this->later(0);
    expect($this->entered())->toBe([$sunday->id, $weekday->id])
        ->and($this->runs()[1]->context['props'])->toEqual(['subscription_id' => '700', 'status' => 'active', 'next_payment_at' => '2026-12-18T19:00:00Z', 'total' => '89000.00', 'currency' => 'COP', 'billing_period' => 'month']);
});

it('no avisa la que está en pausa, cancelada o por cancelar, ni la que nunca tuvo más días que esos', function (string $event, string $status, string $next) {
    $this->waitingFlow($this->watchOf('subscription_renews', 5, 'days'));
    wsoSubscription($this, $event, $next, $status);

    foreach (['2026-11-19', '2026-11-20', '2026-11-21', '2026-12-11', '2026-12-12', '2026-12-14'] as $day) {
        $this->travelTo(CarbonImmutable::parse($day.' 09:30:00', 'America/Bogota'));
        $this->later(0);
    }

    expect($this->entered())->toBe([]);
})->with([
    'en pausa' => ['subscription.paused', 'on-hold', '2026-12-18 14:00:00'],
    'cancelada' => ['subscription.cancelled', 'cancelled', '2026-12-18 14:00:00'],
    'pidió cancelar' => ['subscription.cancel_requested', 'pending-cancel', '2026-12-18 14:00:00'],
    'se cobra cada tres días' => ['subscription.renewed', 'active', '2026-11-21 14:00:00'],
]);

it('si se cobra antes o la cancelan, el segundo mensaje ya no sale', function (string $event, string $status, ?string $next) {
    $this->waitingFlow($this->watchOf('subscription_renews', 5, 'days'), [$this->messageStep('uno'), $this->waitStep(2, 'days'), $this->messageStep('dos')]);
    wsoSubscription($this, 'subscription.renewed', '2026-12-18 14:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Bogota'));
    $this->later(0);
    expect($this->sent->dispatched)->toHaveCount(1);

    $this->travel(1)->hours();
    wsoSubscription($this, $event, $next, $status);
    $this->later(2 * 1440);

    [$run] = $this->runs();
    expect($this->sent->dispatched)->toHaveCount(1)->and($run->status)->toBe(FlowRun::EXITED);
})->with([
    'la pagó antes' => ['subscription.renewed', 'active', '2027-01-18 14:00:00'],
    'la canceló' => ['subscription.cancelled', 'cancelled', null],
]);

it('un evento que llega tarde no cambia la suscripción, y lo importado cuenta como de hoy', function () {
    $day = fn (StoreSubscription $s): string => $s->next_payment_at->setTimezone('America/Bogota')->toDateString();
    wsoSubscription($this, 'subscription.cancelled', null, 'cancelled');
    $late = wsoSubscription($this, 'subscription.renewed', '2026-12-18 14:00:00', at: now()->subDay()->toIso8601ZuluString());
    expect([$late->status, $late->next_payment_at])->toBe(['cancelled', null]);

    // La importación trae la fecha en que se creó, pero cómo está hoy.
    $created = now()->subYear()->toIso8601ZuluString();
    $imported = wsoSubscription($this, 'subscription.created', '2026-12-01 10:00:00', id: '900', type: 'import', at: $created);
    expect([$imported->status, $day($imported)])->toBe(['active', '2026-12-01'])->and($imported->dated_at->isAfter(now()->subMinutes(20)))->toBeTrue();
    expect($imported->contact_id)->not->toBeNull()->toBe($late->contact_id);
});

it('las suscripciones que ya habían llegado se guardan una sola vez, como estaban en su último evento', function () {
    wsoSubscription($this, 'subscription.created', '2026-11-25 14:00:00', at: now()->subDays(20)->toIso8601ZuluString());
    $kept = wsoSubscription($this, 'subscription.renewed', '2026-12-18 14:00:00', at: now()->subDay()->toIso8601ZuluString());
    wsoSubscription($this, 'subscription.cancelled', null, 'cancelled', '701');
    $this->inside(fn () => StoreSubscription::query()->delete());

    $this->artisan('igr:subscriptions:fill --pending')->assertSuccessful();

    $rows = $this->inside(fn () => StoreSubscription::query()->orderBy('external_id')->get());
    expect($rows->map(fn ($s) => [$s->external_id, $s->status, $s->next_payment_at?->toIso8601ZuluString(), $s->contact_id])->all())->toBe([
        ['700', 'active', '2026-12-18T19:00:00Z', $kept->contact_id], ['701', 'cancelled', null, $kept->contact_id],
    ])->and($rows[0]->dated_at->toDateString())->toBe(now()->subDay()->toDateString())->and($this->ws->refresh()->setting('subscriptions_filled_at'))->not->toBeNull();

    $this->inside(fn () => StoreSubscription::query()->delete());
    $this->artisan('igr:subscriptions:fill --pending')->assertSuccessful();
    expect($this->inside(fn () => StoreSubscription::query()->count()))->toBe(0);
});

it('se ofrecen a la tienda que envía y a la que vende suscripciones', function () {
    $offered = fn (string $key): bool => $this->inside(fn () => app(WatchedMoments::class)->get($key)->available($this->ws));
    wsoOrder($this, '1001', ['shipping_method' => null]);
    expect([$offered('order_not_shipped'), $offered('subscription_renews')])->toBe([false, false]);

    wsoOrder($this, '1002');
    wsoSubscription($this, 'subscription.created', '2026-12-18 14:00:00');
    expect([$offered('order_not_shipped'), $offered('subscription_renews')])->toBe([true, true]);
});

it('el mensaje dice cuándo se renueva y cuánto vale, como está hoy en la tienda', function () {
    $this->waitingFlow($this->watchOf('subscription_renews', 5, 'days'));
    wsoSubscription($this, 'subscription.renewed', '2026-12-18 14:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Bogota'));
    $this->later(0);
    [$run] = $this->runs();
    $vars = fn () => $this->inside(fn () => TemplateContext::build(new RunState($this->ws, Flow::query()->findOrFail($run->flow_id), $run, Graph::fromArray(['nodes' => []]), $this->contact, 1, null, CarbonImmutable::now())))['suscripcion'];

    expect($vars()['valor'])->toBe('89000.00')->and($vars()['moneda'])->toBe('COP')->and($vars()['fecha'])->toContain('18')->toContain('diciembre');

    // La tienda corrió la fecha y el precio entre un mensaje y otro.
    $this->inside(fn () => StoreSubscription::query()->update(['next_payment_at' => CarbonImmutable::parse('2026-12-20 14:00:00', 'America/Bogota')->utc(), 'total' => '95000.00']));
    expect($vars()['valor'])->toBe('95000.00')->and($vars()['fecha'])->toContain('20');
});
