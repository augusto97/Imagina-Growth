<?php

use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * El Inicio compara el mes en curso con el mismo tramo del mes anterior (0.26.1): el 20 de noviembre, del 1 al 20 de
 * octubre, no octubre completo (salía siempre en rojo a mitad de mes) ni los 20 días de antes («Tu negocio»).
 */

beforeEach(function () {
    FakeAiGateway::install();
    // Viernes 20 de noviembre de 2026, 10:30 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:30', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
});

function stretchSale($test, int $amount, string $at): void
{
    $when = CarbonImmutable::parse($at, 'America/Bogota')->utc();
    $msg = strtoupper((string) Str::ulid());
    DB::table('messages')->insert(['id' => $msg, 'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'kind' => 'service', 'source_type' => 'inbox',
        'created_at' => $when, 'updated_at' => $when]);
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id,
        'external_id' => (string) Str::uuid(), 'status' => 'processing', 'is_paid' => true, 'paid_at' => $when, 'currency' => 'COP', 'total' => $amount,
        'total_ws' => $amount, 'attributed_message_id' => $msg, 'created_at' => $when, 'updated_at' => $when]);
}

it('el mismo tramo del mes anterior llega hasta la misma hora y nunca pasa del final de ese mes', function () {
    $ws = $this->ws;
    $at = fn (string $s) => CarbonImmutable::parse($s, 'America/Bogota');
    $range = fn (string $now) => array_map(fn (CarbonImmutable $d) => $d->format('Y-m-d H:i'), MoneyGenerated::sameStretchLastMonth($ws, $at($now)));

    expect($range('2026-12-10 14:37'))->toBe(['2026-11-01 00:00', '2026-11-10 14:00'])
        // El 31 de marzo se compara con todo febrero, no se mete en marzo.
        ->and($range('2027-03-31 18:00'))->toBe(['2027-02-01 00:00', '2027-03-01 00:00'])
        // En la primera hora del mes, una hora del mes anterior (nunca un tramo vacío).
        ->and($range('2026-12-01 00:20'))->toBe(['2026-11-01 00:00', '2026-11-01 01:00']);

    // «Tu negocio»: los mismos días del mes anterior, no los días de antes.
    $period = Period::make('America/Bogota', '2026-12-01', '2026-12-10', 'month', 'day')->toArray();
    expect($period['compare'])->toBe(['mode' => 'month', 'from' => '2026-11-01', 'to' => '2026-11-10'])
        ->and(Period::make('America/Bogota', '2027-03-01', '2027-03-31', 'month', 'day')->toArray()['compare'])
        ->toBe(['mode' => 'month', 'from' => '2027-02-01', 'to' => '2027-02-28']);
});

it('las ventas desde conversaciones, el dinero generado y «Tu negocio» se comparan con el mismo tramo de octubre', function () {
    stretchSale($this, 100000, '2026-11-12 09:00');
    stretchSale($this, 50000, '2026-10-15 12:00');   // dentro del 1 al 20 de octubre a las 10:00
    stretchSale($this, 50000, '2026-10-20 09:59');   // justo antes de la misma hora
    stretchSale($this, 400000, '2026-10-20 11:00');  // después de la misma hora: no cuenta
    stretchSale($this, 900000, '2026-10-28 12:00');  // fin de mes: no cuenta

    $home = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json();
    $sales = $home['conversations']['sales'];
    expect($sales['previous'])->toMatchArray(['total' => '100000.00', 'orders' => 2, 'from' => '2026-10-01', 'to' => '2026-10-20'])
        ->and((float) $sales['change_pct'])->toBe(0.0)
        ->and($home['money']['previous'])->toMatchArray(['from' => '2026-10-01', 'to' => '2026-10-20'])
        ->and($home['kpis']['period']['compare'])->toMatchArray(['mode' => 'month', 'from' => '2026-10-01', 'to' => '2026-10-20']);
});
