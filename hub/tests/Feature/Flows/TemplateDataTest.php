<?php

use App\Domain\Commerce\Models\Cart;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Support\TriggerData;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Los datos que pide una plantilla (0.84.0, M7), con las plantillas de verdad de la biblioteca y el despachador real: antes una
 * automatización sin carrito aceptaba el recordatorio de carrito, decía «Listo para publicar» y no le llegaba a nadie.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    Queue::fake([SendMessageJob::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota')); // jueves
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    // La plantilla con su texto de verdad, en lugar del «Hola» de las pruebas.
    $this->real = fn (string ...$keys) => ($this->in)(function () use ($keys): void {
        foreach ($keys as $key) {
            $entry = TemplateLibrary::entry($key);
            $attributes = TemplateLibrary::attributes($key);
            $row = Template::query()->where('library_key', $key)->firstOrFail();
            $row->forceFill(array_diff_key($attributes, ['status' => 1]))->save();
            if ($row->wa_template_id !== null) {
                WaTemplate::query()->findOrFail($row->wa_template_id)->forceFill(['components' => WhatsAppLibrary::components(WhatsAppLibrary::compile($entry, $attributes['body_text']))])->save();
            }
        }
    });
    $this->tick = function (int $minutes): void {
        $this->travel($minutes)->minutes();
        $this->artisan('igr:flows:tick')->assertSuccessful();
    };
});

it('el WhatsApp del checkout abandonado sale con el enlace a su carrito', function () {
    ($this->real)('wa_abandoned_checkout', 'abandoned_checkout');
    ($this->in)(fn () => Cart::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => 'c_pago', 'contact_id' => $this->contact->id, 'status' => 'active',
        'items' => [['product_id' => '88', 'qty' => 2, 'name' => 'Pintura Azul 1 galón', 'price' => '141000.00']], 'items_count' => 2, 'subtotal' => '282000.00', 'subtotal_ws' => '282000.00', 'currency' => 'COP',
        'checkout_started_at' => now(), 'last_activity_at' => now()]));
    $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_checkout'), ['activate' => true])->assertCreated()->assertJsonPath('status', 'active');
    // Así llega del navegador: solo la referencia del carrito, sin el enlace ni los productos.
    $this->flowEvent('checkout.started', ['cart_token' => 'c_pago', 'subtotal' => '282000.00', 'items_count' => 2, 'currency' => 'COP']);
    ($this->tick)(31);

    $sent = ($this->in)(fn () => Message::query()->get());
    expect($sent->map(fn (Message $m) => $m->channel->value)->all())->toBe(['whatsapp'])
        ->and(json_encode(($this->in)(fn () => [$sent[0]->payload, DB::table('tracked_links')->pluck('url')]), JSON_UNESCAPED_SLASHES))->toContain('igr_cart=');
});

/** El recorrido de una automatización con esos pasos, uno detrás de otro. */
function dataGraph(array ...$steps): array
{
    $nodes = [['id' => 'trigger', 'type' => 'trigger', 'config' => []]];
    $edges = [];
    foreach ($steps as $i => [$type, $config]) {
        $edges[] = ['from' => $nodes[$i]['id'], 'to' => 'n'.($i + 1)];
        $nodes[] = ['id' => 'n'.($i + 1), 'type' => $type, 'config' => $config];
    }

    return ['nodes' => $nodes, 'edges' => $edges];
}

it('no publica un mensaje que necesita datos que la automatización no tiene por cómo empieza, y dice cuál falta', function (array $trigger, string $type, string $key, ?string $data) {
    ($this->real)($key);
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Prueba'])->assertCreated()->json('id');
    $issues = $this->actingAs($this->owner)->patchJson($this->api("/{$id}"), ['trigger' => $trigger, 'graph' => dataGraph([$type, ['template_key' => $key]])])->assertOk()->json('issues');

    if ($data === null) {
        expect($issues)->toBe([]);
        $this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertOk();

        return;
    }
    expect($issues['n1'][0])->toContain("necesita {$data}")->toContain('Cuándo empieza');
    $this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertUnprocessable()->assertJsonValidationErrors(['graph.nodes.n1']);
})->with([
    'el carrito en una que empieza a mano' => [['type' => 'manual'], 'send_whatsapp', 'wa_abandoned_cart_1', 'un carrito'],
    'el carrito en un cumpleaños' => [['type' => 'date', 'attribute' => 'birthday', 'offset_days' => 0, 'hour' => 9], 'send_whatsapp', 'wa_abandoned_cart_1', 'un carrito'],
    'el carrito al dejar un carrito' => [['type' => 'event', 'event' => 'cart.abandoned'], 'send_whatsapp', 'wa_abandoned_cart_1', null],
    'el pago pendiente con un pedido ya pagado' => [['type' => 'event', 'event' => 'order.paid'], 'send_email', 'payment_pending_transfer', 'un pedido que espera el pago'],
    'el pago pendiente con un pedido por pagar' => [['type' => 'event', 'event' => 'order.payment_pending'], 'send_email', 'payment_pending_transfer', null],
    'la cita con un formulario' => [['type' => 'event', 'event' => 'form.submitted'], 'send_whatsapp', 'wa_appointment_confirm', 'una cita'],
    'la cita al agendar' => [['type' => 'event', 'event' => 'appointment.booked'], 'send_whatsapp', 'wa_appointment_confirm', null],
    'lo que tiene respaldo no bloquea' => [['type' => 'manual'], 'send_whatsapp', 'wa_replenishment', null],
    'los datos de otro sistema no se saben' => [['type' => 'webhook'], 'send_whatsapp', 'wa_abandoned_cart_1', null],
]);

it('un mensaje con cupón necesita un paso «Cupón» antes', function () {
    ($this->real)('wa_birthday');
    $birthday = ['type' => 'date', 'attribute' => 'birthday', 'offset_days' => 0, 'hour' => 9];
    $save = fn (array $graph): array => $this->actingAs($this->owner)->patchJson($this->api("/{$this->flow}"), ['trigger' => $birthday, 'graph' => $graph])->assertOk()->json('issues');
    $this->flow = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Cumpleaños'])->assertCreated()->json('id');

    expect($save(dataGraph(['send_whatsapp', ['template_key' => 'wa_birthday']]))['n1'][0])->toContain('no se crea ninguno')->toContain('Agrega un paso «Cupón» antes')
        ->and($save(dataGraph(['coupon', ['kind' => 'percent', 'amount' => 10, 'expires_in_days' => 7]], ['wait', ['duration' => ['value' => 1, 'unit' => 'hours']]], ['send_whatsapp', ['template_key' => 'wa_birthday']])))->toBe([]);
});

it('ninguna automatización lista usa un mensaje que necesita algo que su inicio no trae', function () {
    $wrong = [];
    $seen = 0;
    foreach ([...FlowLibrary::all(), ...FlowLibrary::extras()] as $flow) {
        $graph = Graph::fromArray((array) ($flow['graph'] ?? []));
        foreach ($graph->nodes as $node) {
            $key = $node['config']['template_key'] ?? null;
            if (! str_starts_with($node['type'], 'send_') || ! is_string($key) || TemplateLibrary::entry($key) === null) {
                continue;
            }
            $seen++;
            $needs = TemplateNeeds::of((new Template)->forceFill(['wa_template_id' => str_starts_with($key, 'wa_') ? 'enlazada' : null] + TemplateLibrary::attributes($key)))['needs'];
            if (($missing = TriggerData::missing($needs, $flow['trigger'], $graph, $node['id'])) !== []) {
                $wrong[] = $flow['key'].' / '.$key.': '.implode(', ', $missing);
            }
        }
    }
    expect($seen)->toBeGreaterThan(60)->and($wrong)->toBe([]);
});

it('el constructor recibe qué necesita cada mensaje y qué trae cada inicio', function () {
    ($this->real)('wa_abandoned_cart_1', 'wa_replenishment');
    $options = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json();
    $of = fn (string $key) => collect($options['templates'])->firstWhere('library_key', $key);

    expect($of('wa_abandoned_cart_1'))->toMatchArray(['about' => ['carrito'], 'needs' => ['carrito']])
        ->and($of('wa_replenishment'))->toMatchArray(['about' => ['producto'], 'needs' => []])
        ->and($of('welcome_1'))->toMatchArray(['about' => [], 'needs' => []])
        ->and($options['event_data']['cart.abandoned'])->toBe(['carrito'])->and($options['event_data']['order.payment_pending'])->toBe(['pedido', 'pago'])
        ->and($options['date_data'])->toBe(['expected_next_order_at' => ['carrito', 'producto']])
        ->and($options['event_data'])->not->toHaveKey('customer.registered');
});
