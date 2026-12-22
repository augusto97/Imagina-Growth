<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/*
 * «Pago pendiente» con cualquier pasarela (0.75.0): el recordatorio sale a los 35 minutos del pedido, antes de que
 * WooCommerce lo cancele; con transferencia lleva los datos de la cuenta, y no sale si ya no hay nada que cobrar.
 */

beforeEach(function () {
    $this->flowWorld();
    $this->fake = FakeMessageDispatcher::install();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->placed = CarbonImmutable::now();
    ($this->in)(fn () => app(CreateFlowFromLibrary::class)->handle('payment_pending', true));
});

function pendingOrder($test, string $id, array $attrs = []): Order
{
    return ($test->in)(fn () => Order::query()->forceCreate($attrs + [
        'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => $id, 'contact_id' => $test->contact->id,
        'status' => 'pending', 'currency' => 'COP', 'total' => 282000, 'is_paid' => false, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

function pendingEvent($test, string $id, array $props = []): void
{
    $test->flowEvent('order.payment_pending', $props + [
        'order_id' => $id, 'payment_method' => 'wompi_pse', 'total' => '282000.00', 'currency' => 'COP', 'pay_url' => "https://tienda.co/checkout/order-pay/{$id}/?key=wc_order_x", 'pay_instructions' => null,
        'order' => $test->orderSnapshot(['order_id' => $id, 'number' => $id, 'status' => 'pending', 'created_at' => $test->placed->toIso8601String()]),
    ]);
}

function pendingRuns($test)
{
    return ($test->in)(fn () => FlowRun::query()->orderBy('id')->get());
}

function pendingTickAt($test, int $minutes): void
{
    $test->travelTo($test->placed->addMinutes($minutes));
    $test->artisan('igr:flows:tick')->assertSuccessful();
}

/** Las plantillas que se mandaron, por su clave de la biblioteca. */
function pendingSent($test): array
{
    return array_map(fn ($m) => (string) DB::table('templates')->where('id', $m->templateId)->value('library_key'), $test->fake->dispatched);
}

it('recuerda el pago a los 35 minutos del pedido con el enlace de cualquier pasarela', function (int $eventAt) {
    pendingOrder($this, '2001');
    $this->travelTo($this->placed->addMinutes($eventAt));   // 22: plugin 0.1.25; 0: uno anterior, que avisaba de una vez
    pendingEvent($this, '2001');
    pendingTickAt($this, 34);
    expect($this->fake->dispatched)->toBe([]);

    pendingTickAt($this, 36);
    expect(pendingSent($this))->toBe(['wa_payment_pending_1'])
        ->and($this->fake->dispatched[0]->context['pedido']['url_pago'])->toBe('https://tienda.co/checkout/order-pay/2001/?key=wc_order_x')
        ->and($this->fake->dispatched[0]->context['pedido'])->not->toHaveKey('datos_pago');

    // Al día siguiente, el último aviso, si nadie lo canceló.
    pendingTickAt($this, 36 + 22 * 60 + 1);
    expect(pendingSent($this))->toBe(['wa_payment_pending_1', 'wa_payment_pending_2']);
})->with([22, 0]);

it('con transferencia manda los datos de la cuenta en vez del enlace', function () {
    pendingOrder($this, '2002', ['status' => 'on-hold']);
    pendingEvent($this, '2002', ['payment_method' => 'bacs', 'pay_instructions' => 'Bancolombia ahorros 123-456789-00 (Pinturas La 14 SAS)']);
    pendingTickAt($this, 36);
    pendingTickAt($this, 36 + 22 * 60 + 1);
    expect(pendingSent($this))->toBe(['wa_payment_pending_transfer', 'wa_payment_pending_transfer'])
        ->and($this->fake->dispatched[0]->context['pedido']['datos_pago'])->toBe('Bancolombia ahorros 123-456789-00 (Pinturas La 14 SAS)');
});

it('no recuerda un pedido pagado, cancelado, contraentrega o de quien ya hizo otro', function (array $attrs, bool $again, string $status = 'completed', string $reason = 'exit_node') {
    $order = pendingOrder($this, '2003');
    pendingEvent($this, '2003');
    $this->travelTo($this->placed->addMinutes(25));
    ($this->in)(fn () => $order->forceFill($attrs)->save());
    if ($again) {
        pendingOrder($this, '2004', ['status' => 'processing', 'is_paid' => true]);
    }
    pendingTickAt($this, 36);
    expect($this->fake->dispatched)->toBe([])->and(pendingRuns($this)->sole()->status)->toBe($status)->and(pendingRuns($this)->sole()->exit_reason)->toBe($reason);
})->with([
    'pagado' => [['is_paid' => true, 'status' => 'processing'], false],
    'cancelado' => [['status' => 'cancelled'], false, 'exited', 'order_closed'],
    'borrado' => [['status' => 'trash'], false, 'exited', 'order_closed'],
    'contraentrega' => [['is_cod' => true], false],
    'otro pedido' => [[], true],
]);

it('un pago rechazado sigue esperando: el enlace sirve para reintentar', function () {
    pendingOrder($this, '2005', ['status' => 'failed']);
    pendingEvent($this, '2005');
    pendingTickAt($this, 36);
    expect(pendingSent($this))->toBe(['wa_payment_pending_1']);
});

it('si hace otro pedido el recorrido termina y el recordatorio es del último', function () {
    pendingOrder($this, '2006');
    pendingEvent($this, '2006');
    pendingTickAt($this, 36);
    $this->placed = CarbonImmutable::now()->addHour();
    $this->travelTo($this->placed);
    pendingOrder($this, '2007');
    $this->flowEvent('order.created', ['order' => $this->orderSnapshot(['order_id' => '2007'])]);
    expect(pendingRuns($this)->sole()->fresh()->status)->not->toBe('waiting');

    $this->travelTo($this->placed->addMinutes(22));
    pendingEvent($this, '2007');
    pendingTickAt($this, 36);
    expect(pendingSent($this))->toBe(['wa_payment_pending_1', 'wa_payment_pending_1'])
        ->and($this->fake->dispatched[1]->context['pedido']['numero'])->toBe('2007');
});

it('las automatizaciones que ya existían pasan a 35 minutos solo si nadie cambió la espera, y se puede deshacer', function () {
    $wait = fn (Flow $flow): array => ($this->in)(fn () => collect(FlowVersion::query()->where('flow_id', $flow->id)->firstOrFail()->graph['nodes'])->firstWhere('id', 'w1')['config']);
    $make = function (array $config, string $key = 'payment_pending'): Flow {
        return ($this->in)(function () use ($config, $key) {
            $flow = Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Pago', 'status' => 'active', 'template_key' => $key, 'trigger' => ['type' => 'event', 'event' => 'order.payment_pending']]);
            FlowVersion::query()->create(['workspace_id' => $this->ws->id, 'flow_id' => $flow->id, 'version' => 1, 'published_at' => now(), 'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'wait', 'config' => $config]], 'edges' => [['from' => 'trigger', 'to' => 'w1']]]]);

            return $flow;
        });
    };
    $twoHours = ['mode' => 'duration', 'duration' => ['value' => 2, 'unit' => 'hours']];
    $old = $make(['duration' => ['unit' => 'hours', 'value' => 2], 'mode' => 'duration']);
    $edited = $make(['mode' => 'duration', 'duration' => ['value' => 3, 'unit' => 'hours']]);
    $other = $make($twoHours, 'browse_abandonment');

    $migration = require database_path('migrations/2027_09_07_750401_remind_pending_payments_before_cancellation.php');
    $migration->up();
    $migration->up();
    expect($wait($old))->toBe(FlowLibrary::PAYMENT_WAIT)->and($wait($edited)['duration']['value'])->toBe(3)->and($wait($other))->toBe($twoHours);
    $migration->down();
    expect($wait($old))->toBe($twoHours);
});
