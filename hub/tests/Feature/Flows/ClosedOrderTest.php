<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/*
 * Una automatización que empezó por un pedido termina si ese pedido se cancela, se reembolsa o se borra (0.78.0), y antes
 * de cada mensaje se vuelve a mirar cómo va el pedido.
 */

beforeEach(function () {
    $this->flowWorld();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->order = ($this->in)(fn () => Order::query()->forceCreate([
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '3001', 'contact_id' => $this->contact->id,
        'status' => 'processing', 'currency' => 'COP', 'total' => 90000, 'is_paid' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
});

/** Una automatización activa que empieza con `$event` y sigue estos nodos en cadena. */
function closedOrderFlow($test, string $event, array $nodes): void
{
    $ids = ['trigger', ...array_column($nodes, 'id')];
    $edges = [];
    foreach (array_slice($ids, 1) as $i => $id) {
        $from = $ids[$i];
        $edges[] = ['from' => $from, 'to' => $id] + (($nodes[$i - 1]['type'] ?? '') === 'wait_event' ? ['branch' => 'event'] : []);
    }
    ($test->in)(function () use ($event, $nodes, $edges) {
        $flow = app(SaveFlow::class)->handle(null, [
            'name' => 'Prueba', 'trigger' => ['type' => 'event', 'event' => $event, 'filters' => []], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$nodes], 'edges' => $edges],
        ])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
}

function closedOrderSend(string $id = 'wa'): array
{
    return ['id' => $id, 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_cod_confirm', 'kind' => 'utility', 'reclassify_reason' => 'Aviso del pedido que la persona hizo']];
}

function closedOrderWait(string $id = 'w', int $hours = 2): array
{
    return ['id' => $id, 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => $hours, 'unit' => 'hours']]];
}

function closedOrderRun($test): FlowRun
{
    return ($test->in)(fn () => FlowRun::query()->sole());
}

function closedOrderStatus($test, string $status): void
{
    ($test->in)(fn () => $test->order->forceFill(['status' => $status])->save());
}

function closedOrderTick($test, int $minutes): void
{
    $test->travel($minutes)->minutes();
    $test->artisan('igr:flows:tick')->assertSuccessful();
}

it('cancelar, reembolsar o borrar el pedido termina en el momento la automatización que esperaba', function (string $event, array $props, string $status) {
    closedOrderFlow($this, 'order.paid', [closedOrderWait(), closedOrderSend()]);
    $this->flowEvent('order.paid', ['order' => $this->orderSnapshot(['order_id' => '3001'])]);
    expect(closedOrderRun($this)->status)->toBe('waiting');

    closedOrderStatus($this, $status);
    $this->flowEvent($event, $props + ['order_id' => '3001']);

    expect(closedOrderRun($this)->status)->toBe('exited')->and(closedOrderRun($this)->exit_reason)->toBe('order_closed');
    closedOrderTick($this, 130);
    expect($this->fake->dispatched)->toBe([]);
})->with([
    'cancelado' => ['order.cancelled', [], 'cancelled'],
    'reembolsado completo' => ['order.refunded', ['amount' => '90000.00', 'is_full' => true], 'refunded'],
    'a la papelera' => ['order.status_changed', ['from' => 'processing', 'to' => 'trash'], 'trash'],
]);

it('otro pedido cancelado o un reembolso parcial no la detienen', function () {
    closedOrderFlow($this, 'order.paid', [closedOrderWait(), closedOrderSend()]);
    $this->flowEvent('order.paid', ['order' => $this->orderSnapshot(['order_id' => '3001'])]);
    $this->flowEvent('order.cancelled', ['order_id' => '2999']);
    $this->flowEvent('order.refunded', ['order_id' => '3001', 'amount' => '10000.00', 'is_full' => false]);
    closedOrderTick($this, 130);
    expect($this->fake->dispatched)->toHaveCount(1);
});

it('aunque el aviso no llegue, al terminar la espera se mira cómo va el pedido', function (string $status, int $sent) {
    closedOrderFlow($this, 'order.created', [closedOrderWait(), closedOrderSend()]);
    $this->flowEvent('order.created', ['order' => $this->orderSnapshot(['order_id' => '3001'])]);
    closedOrderStatus($this, $status);
    closedOrderTick($this, 130);
    expect($this->fake->dispatched)->toHaveCount($sent)->and(closedOrderRun($this)->exit_reason)->toBe($sent === 0 ? 'order_closed' : 'completed');
})->with([['cancelled', 0], ['failed', 0], ['trash', 0], ['refunded', 0], ['completed', 1]]);

it('la de «Pedido cancelado» sí escribe si el pedido está cancelado, y no si después lo borran', function (string $status, int $sent) {
    closedOrderStatus($this, 'cancelled');
    closedOrderFlow($this, 'order.cancelled', [closedOrderWait(), closedOrderSend()]);
    $this->flowEvent('order.cancelled', ['order_id' => '3001']);
    closedOrderStatus($this, $status);
    closedOrderTick($this, 130);
    expect($this->fake->dispatched)->toHaveCount($sent);
})->with([['cancelled', 1], ['trash', 0]]);

it('la que esperaba la cancelación para escribir de eso sigue por su rama', function () {
    closedOrderFlow($this, 'order.paid', [['id' => 'we', 'type' => 'wait_event', 'config' => ['event' => 'order.cancelled', 'timeout' => ['value' => 2, 'unit' => 'days'], 'filters' => []]], closedOrderSend()]);
    $this->flowEvent('order.paid', ['order' => $this->orderSnapshot(['order_id' => '3001'])]);
    closedOrderStatus($this, 'cancelled');
    $this->flowEvent('order.cancelled', ['order_id' => '3001']);
    expect($this->fake->dispatched)->toHaveCount(1);
});

it('borrar o restaurar un pedido no empieza ninguna automatización', function () {
    closedOrderFlow($this, 'order.status_changed', [closedOrderSend()]);
    $this->flowEvent('order.status_changed', ['order_id' => '3001', 'from' => 'processing', 'to' => 'trash']);
    $this->flowEvent('order.status_changed', ['order_id' => '3001', 'from' => 'trash', 'to' => 'processing', 'order' => $this->orderSnapshot(['order_id' => '3001'])]);
    expect(($this->in)(fn () => FlowRun::query()->count()))->toBe(0);
    $this->flowEvent('order.status_changed', ['order_id' => '3001', 'from' => 'processing', 'to' => 'enviado']);
    expect(($this->in)(fn () => FlowRun::query()->count()))->toBe(1);
});
