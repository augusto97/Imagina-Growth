<?php

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Support\AdVisitsFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Las citas de cada cliente en el panel de la agencia (0.94.0): cuántas personas llegaron este mes y cuánto costó cada una, con las cifras de
 * «Del anuncio a la venta» de ese negocio. Un cliente sin agenda no las trae.
 */

uses(AdVisitsFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    config(['igr.analytics.cache' => false]);
    $this->w = AgencyWorld::make($this);
    $this->come = function (Workspace $ws, int $n, string $status): void {
        foreach (range(1, $n) as $i) {
            $c = $this->visitContact($ws, "{$status}-{$i}");
            $this->adChat($c, 'AD1', '2026-12-03 14:00:00');
            $this->visit($c, '2026-12-03 15:00:00', ['status' => $status]);
        }
    };
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada cliente con agenda trae sus citas del mes y lo que costó cada persona que llegó', function () {
    $w = $this->w;
    $this->visitService($w->a);
    $this->coveredMeta($w->a);
    $this->adSpend($w->a, '2026-12-03', 'C1', 'Valoración gratis', 'AD1', 80000);
    ($this->come)($w->a, 4, 'completed');
    ($this->come)($w->a, 2, 'no_show');

    $clients = collect($this->actingAs($w->owner)->getJson($w->api($w->a, 'agency/overview'))->assertOk()->json('clients'))->keyBy('name');
    expect($clients['Pinturas La 14']['visits'])->toBe(['currency' => 'COP', 'visits' => 6, 'arrived' => 4, 'upcoming' => 0, 'unmarked' => 2, 'spend' => '80000.00', 'cost_per_arrival' => '20000.00'])
        ->and($clients['Café Sierra']['visits'])->toBeNull();
});
