<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * 0.84.0, R18 (auditoría de diciembre): un negocio nuevo no se compara con un tramo en el que casi no existía. «Vendiste
 * 497,9 % más que en el periodo anterior» salía cuando la tienda llevaba dos meses y se miraban doce.
 */

beforeEach(function () {
    FakeAiGateway::install();
    // Miércoles 23 de diciembre de 2026, 10:30 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:30', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->actingAs($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}";
});

function historyOrder($test, int $amount, string $at): void
{
    $when = CarbonImmutable::parse($at, 'America/Bogota')->utc();
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => $when, 'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount, 'created_at' => $when, 'updated_at' => $when]);
}

it('sin historia en el periodo anterior no hay porcentaje, y dice desde cuándo hay datos', function () {
    historyOrder($this, 100000, '2025-10-22 12:00');
    historyOrder($this, 500000, '2026-12-01 12:00');

    // Doce meses contra los doce anteriores: la tienda abrió el 22 de octubre de 2025.
    $res = $this->getJson("{$this->url}/analytics/summary?from=2026-01-01&to=2026-12-23&compare=previous")->assertOk();
    expect($res->json('period.compare'))->toBeNull()
        ->and($res->json('period.history_from'))->toBe('2025-10-22')
        ->and($res->json('data.sales.compare'))->toBeNull()
        ->and($res->json('data.generated.previous'))->toBeNull();

    // Los 30 días de antes ya caen con la tienda abierta: se comparan.
    $res = $this->getJson("{$this->url}/analytics/summary?from=2026-11-24&to=2026-12-23&compare=previous")->assertOk();
    expect($res->json('period.compare.from'))->toBe('2026-10-25')->and($res->json('period.history_from'))->toBeNull();
});

it('una tienda que abrió a los pocos días de empezar el tramo sí se compara', function () {
    historyOrder($this, 100000, '2026-11-02 12:00');
    historyOrder($this, 200000, '2026-12-02 12:00');
    $res = $this->getJson("{$this->url}/analytics/summary?from=2026-12-01&to=2026-12-23")->assertOk();
    expect($res->json('period.compare.from'))->toBe('2026-11-01')->and($res->json('period.history_from'))->toBeNull();
});

it('el Inicio tampoco compara el mes de una tienda que abrió a mitad del pasado', function () {
    historyOrder($this, 100000, '2026-11-20 12:00');
    historyOrder($this, 900000, '2026-12-02 12:00');
    $home = $this->getJson("{$this->url}/home")->assertOk()->json();
    expect($home['kpis']['period']['compare'])->toBeNull()
        ->and($home['kpis']['metrics']['revenue'])->toMatchArray(['value' => 900000, 'previous' => null, 'change_pct' => null])
        ->and($home['money']['change_pct'])->toBeNull()
        ->and($home['money']['daily']['previous'])->toBe([])
        ->and($home['conversations']['sales']['change_pct'])->toBeNull();

    // Un mes después ya hay con qué comparar.
    $this->travelTo(CarbonImmutable::parse('2027-01-23 10:30', 'America/Bogota'));
    expect($this->getJson("{$this->url}/home")->assertOk()->json('kpis.period.compare.from'))->toBe('2026-12-01');
});

it('en un negocio de servicios cuenta desde el primer contacto del embudo', function () {
    $lead = fn (string $at) => DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id,
        'contact_id' => tap(strtoupper((string) Str::ulid()), fn (string $id) => DB::table('contacts')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'created_at' => $at, 'updated_at' => $at])),
        'stage' => 'new', 'origin' => 'manual', 'created_at' => $at, 'updated_at' => $at]);
    $lead('2026-11-20 12:00:00');
    $lead('2026-12-10 12:00:00');

    $res = $this->getJson("{$this->url}/services/results?from=2026-12-01&to=2026-12-23")->assertOk();
    expect($res->json('period.compare'))->toBeNull()->and($res->json('period.history_from'))->toBe('2026-11-20')
        ->and($res->json('kpis.leads.previous'))->toBeNull();
});
