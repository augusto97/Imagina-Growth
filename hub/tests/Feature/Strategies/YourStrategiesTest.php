<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * «Tus estrategias» arriba del catálogo (0.34.0, revisión de módulos A7): el dinero de cada una sale de MoneyGenerated,
 * con su cambio frente al mismo tramo del mes anterior, y «Ver los pedidos» trae las ventas que forman esa cifra.
 */

beforeEach(function () {
    FakeAiGateway::install();
    // Viernes 20 de noviembre de 2026, 10:30 a. m. en Bogotá: se compara con el 1 al 20 de octubre a la misma hora.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:30', 'America/Bogota'));
    $this->strategyWorld();
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    $this->flow = $this->inWs(fn () => Flow::query()->where('template_key', 'abandoned_cart')->firstOrFail());
});

function strategyOrder($test, int $amount, string $at, array $attribution): void
{
    $when = CarbonImmutable::parse($at, 'America/Bogota')->utc();
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id,
        'external_id' => (string) Str::uuid(), 'number' => (string) random_int(1000, 9999), 'status' => 'processing', 'is_paid' => true, 'paid_at' => $when,
        'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount, 'created_at' => $when, 'updated_at' => $when] + $attribution);
    // La ingesta mueve la versión de la caché (el último evento del sitio).
    DB::table('sites')->where('id', $test->site->id)->update(['last_event_at' => now()->addMinutes(2 + DB::table('orders')->where('workspace_id', $test->ws->id)->count())]);
}

it('cada estrategia trae su dinero y su cambio frente al mismo tramo del mes anterior', function () {
    $flow = ['attributed_flow_id' => $this->flow->id];
    strategyOrder($this, 282000, '2026-11-12 09:00', $flow);
    strategyOrder($this, 100000, '2026-11-19 18:00', $flow);
    strategyOrder($this, 191000, '2026-10-08 12:00', $flow);   // dentro del 1 al 20 de octubre a las 10:00
    strategyOrder($this, 500000, '2026-10-25 12:00', $flow);   // después del mismo tramo: no cuenta

    $catalog = $this->actingAs($this->owner)->getJson($this->strategies())->assertOk()->json();
    $cart = $this->strategyIn($catalog, 'abandoned_cart');
    expect($cart['result']['revenue'])->toBe('382000.00')
        ->and($cart['result']['orders'])->toBe(2)
        ->and($cart['previous_revenue'])->toBe('191000.00')
        ->and((float) $cart['change_pct'])->toBe(100.0)
        ->and($catalog['previous'])->toMatchArray(['from' => '2026-10-01', 'to' => '2026-10-20', 'revenue' => '191000.00'])
        // Las que no tienen resultado no llevan comparación.
        ->and($this->strategyIn($catalog, 'birthday'))->not->toHaveKey('change_pct');
});

it('sin dinero el mes anterior no hay flecha: no se inventa un porcentaje', function () {
    strategyOrder($this, 282000, '2026-11-12 09:00', ['attributed_flow_id' => $this->flow->id]);

    $cart = $this->strategyIn($this->actingAs($this->owner)->getJson($this->strategies())->assertOk()->json(), 'abandoned_cart');
    expect($cart['previous_revenue'])->toBe('0.00')->and($cart['change_pct'])->toBeNull();
});

it('«Ver los pedidos» trae solo las ventas que forman el dinero de esa estrategia', function () {
    strategyOrder($this, 282000, '2026-11-12 09:00', ['attributed_flow_id' => $this->flow->id]);
    strategyOrder($this, 100000, '2026-11-19 18:00', ['attributed_flow_id' => $this->flow->id]);
    strategyOrder($this, 191000, '2026-10-08 12:00', ['attributed_flow_id' => $this->flow->id]);   // otro mes
    $campaign = strtoupper((string) Str::ulid());
    strategyOrder($this, 75000, '2026-11-15 12:00', ['attributed_campaign_id' => $campaign]);       // una campaña no es de la estrategia
    // Una automatización del flujo y una campaña a la vez: cuenta una sola vez, en la automatización (el orden de MoneyGenerated).
    strategyOrder($this, 50000, '2026-11-16 12:00', ['attributed_flow_id' => $this->flow->id, 'attributed_campaign_id' => $campaign]);

    $url = "/api/w/{$this->ws->publicId()}/home/detail?metric=strategy_sales&period=month&strategy=abandoned_cart";
    $sheet = $this->actingAs($this->owner)->getJson($url)->assertOk()->json();
    expect($sheet['kind'])->toBe('sales')
        ->and($sheet['strategy'])->toBe('abandoned_cart')
        ->and($sheet['total'])->toBe(3)
        ->and(collect($sheet['rows'])->pluck('amount')->all())->toBe(['100000.00', '50000.00', '282000.00'])
        ->and(collect($sheet['rows'])->pluck('by')->unique()->all())->toBe(['flows']);

    // La lista suma lo mismo que la cifra de la estrategia.
    $cart = $this->strategyIn($this->getJson($this->strategies())->json(), 'abandoned_cart');
    expect($cart['result']['revenue'])->toBe('432000.00')->and($cart['result']['orders'])->toBe(3);
});

it('«Ver los pedidos» pide una estrategia que exista', function () {
    $base = "/api/w/{$this->ws->publicId()}/home/detail?metric=strategy_sales&period=month";
    $this->actingAs($this->owner)->getJson($base)->assertUnprocessable()->assertJsonValidationErrors('strategy');
    $this->getJson($base.'&strategy=no_existe')->assertUnprocessable()->assertJsonValidationErrors('strategy');
});
