<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Segments\Models\Segment;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Ideas de «Crear con IA» con tus números (0.34.0, revisión de módulos M13): el tamaño de los grupos y las
 * automatizaciones de un negocio no cambian las ideas de otro, y nadie las ve desde un negocio ajeno.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-07-20 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $this->workspaceFor($owner, "Tienda {$k}")];
    }
});

it('cada negocio ve las ideas de sus grupos', function () {
    app(CurrentWorkspace::class)->run($this->a->ws, function () {
        Segment::query()->where('system_key', 'rfm_champions')->update(['member_count' => 80, 'last_computed_at' => now()]);
        Segment::query()->where('system_key', 'abandoned_cart_7d')->update(['member_count' => 30, 'last_computed_at' => now()]);
    });
    // El carrito abandonado activo de B no le quita la idea a A.
    app(CurrentWorkspace::class)->run($this->b->ws, fn () => Flow::query()->create(['workspace_id' => $this->b->ws->id, 'name' => 'Carrito', 'status' => Flow::ACTIVE, 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned', 'filters' => []]]));

    $api = fn (object $w) => "/api/w/{$w->ws->publicId()}/copilot/ideas";
    $a = collect($this->actingAs($this->a->owner)->getJson($api($this->a))->assertOk()->json('data'))->where('key', '!=', 'moment')->values()->all();
    $b = collect($this->actingAs($this->b->owner)->getJson($api($this->b))->assertOk()->json('data'))->where('key', '!=', 'moment')->values()->all();

    expect($a)->toBe([
        ['kind' => 'campaign', 'key' => 'champions', 'facts' => ['count' => 80]],
        ['kind' => 'flow', 'key' => 'abandoned_cart', 'facts' => ['count' => 30]],
    ])->and($b)->toBe([]);

    $this->actingAs($this->b->owner)->getJson($api($this->a))->assertNotFound();
});
