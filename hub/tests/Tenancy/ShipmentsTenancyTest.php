<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Commerce\Shipping\ShipmentFacts;
use App\Domain\Contacts\Models\Contact;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
 * Envíos (0.49.0, hub/CLAUDE.md §4): los envíos y sus ajustes de un espacio de trabajo no se ven ni se tocan desde otro,
 * aunque los dos tengan un pedido con el mismo número.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site] = $this->connectedSite($ws);
        [$contact, $order] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $site, $k) {
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Ana {$k}", 'country' => 'CO']);
            $order = Order::query()->create(['workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => '1055', 'number' => '1055', 'contact_id' => $contact->id,
                'status' => 'processing', 'is_paid' => true, 'currency' => 'COP', 'subtotal' => '1000.00', 'total' => '1000.00', 'total_ws' => '1000.00', 'refunded' => '0.00']);

            return [$contact, $order];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'site' => $site, 'contact' => $contact, 'order' => $order,
            'api' => "/api/w/{$ws->publicId()}"];
    }
});

function shtStore($test, object $side, string $tracking): void
{
    $id = (string) Str::uuid7();
    event(new EventIngested($side->ws->id, $side->site->id, 'shipment.updated', $id, $side->contact->id, ['occurred_at' => now()->toIso8601String(),
        'properties' => ['order_id' => '1055', 'number' => '1055', 'tracking_number' => $tracking, 'status' => 'shipped', 'source' => 'generic']]));
}

it('la guía de un sitio solo toca el pedido de su espacio de trabajo', function () {
    shtStore($this, $this->a, 'GUIA-A');
    $b = app(CurrentWorkspace::class)->run($this->b->ws, fn () => OrderShipment::query()->count());
    $a = app(CurrentWorkspace::class)->run($this->a->ws, fn () => OrderShipment::query()->sole());
    expect($b)->toBe(0)->and($a->order_id)->toBe($this->a->order->id);
});

it('la pantalla y el ajuste no cruzan de un espacio de trabajo a otro', function () {
    shtStore($this, $this->a, 'GUIA-A');
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/shipping")->assertNotFound();
    $this->actingAs($this->b->owner)->putJson("{$this->a->api}/shipping/settings", ['completed_means' => 'delivered'])->assertNotFound();
    $this->actingAs($this->b->owner)->getJson("{$this->b->api}/shipping")->assertOk()->assertJsonPath('data.stats.total', 0);
    $this->actingAs($this->a->owner)->getJson("{$this->a->api}/shipping")->assertOk()->assertJsonPath('data.stats.total', 1);
});

it('los datos del envío para el chat y el agente piden el espacio de trabajo', function () {
    shtStore($this, $this->a, 'GUIA-A');
    expect(ShipmentFacts::forOrderNumber($this->a->ws->id, $this->a->site->id, '1055'))->not->toBeNull()
        ->and(ShipmentFacts::forOrderNumber($this->b->ws->id, $this->a->site->id, '1055'))->toBeNull()
        ->and(ShipmentFacts::forOrders($this->b->ws->id, [$this->a->order->id]))->toBe([])
        ->and(array_keys(ShipmentFacts::forOrders($this->a->ws->id, [$this->a->order->id])))->toBe([$this->a->order->id]);
});
