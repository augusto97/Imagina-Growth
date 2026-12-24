<?php

require_once __DIR__.'/InsightsHelpers.php';

use App\Domain\Intelligence\Insights\Support\InsightPresenter;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Support\AdVisitsFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * #30 Un anuncio trae a cada persona que llega por mucho menos que otro (0.94.0, docs/diseno/para-la-agencia.md §4): la misma conclusión de «Del
 * anuncio a la venta», con lo que costó de más y el enlace a la cuenta de anuncios. La app no cambia presupuestos.
 */

uses(AdVisitsFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    insightsSetUp($this);
    $this->ws->forceFill(['currency' => 'COP', 'timezone' => 'America/Bogota'])->save();
    $this->visitService($this->ws);
    $this->coveredMeta($this->ws);
    $this->from = function (string $ad, int $n, string $status = 'completed'): array {
        return array_map(function (int $i) use ($ad, $status) {
            $c = $this->visitContact($this->ws, "{$ad}-{$i}");
            $this->adChat($c, $ad, '2026-12-01 14:00:00');

            return $this->visit($c, '2026-12-01 15:00:00', ['status' => $status]);
        }, range(1, $n));
    };
    $this->found = function (): ?object {
        insightsRun($this, ['ad_cost_per_visit'], CarbonImmutable::now('America/Bogota'));

        return insightsOf($this)->firstWhere('detector_key', 'ad_cost_per_visit');
    };
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('dice cuánto costó de más y lleva a la cuenta de anuncios, sin cambiar nada', function () {
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración gratis', 'AD1', 180000);
    $this->adSpend($this->ws, '2026-12-01', 'C2', 'Promo enero', 'AD3', 610000);
    ($this->from)('AD1', 10);
    ($this->from)('AD3', 10);
    $i = ($this->found)();
    expect($i->title)->toBe('«Promo enero» te cuesta $61.000 por cada persona que llega a su cita; «Valoración gratis», $18.000')
        ->and($i->severity)->toBe('warning')
        ->and((float) $i->estimated_impact_ws)->toBe(430000.0); // 10 personas × 43.000 de diferencia
    $row = app(CurrentWorkspace::class)->run($this->ws, fn () => InsightPresenter::make($i, 'COP'));
    expect($row['assumptions'][0])->toContain('10 personas que llegaron por «Promo enero» × $43.000')->and($row['action'])->toMatchArray(['label' => 'Abrir tus anuncios en Meta', 'kind' => 'url', 'also' => ['label' => 'Ver cada anuncio', 'to' => 'medicion?tab=ventas']])
        ->and($row['action']['url'])->toStartWith('https://adsmanager.facebook.com/adsmanager/manage/campaigns')
        ->and($row['facts']['campaigns'])->toBe([
            ['campaign' => 'Valoración gratis', 'platform' => 'Meta', 'spend' => 180000, 'visits' => 10, 'arrived' => 10, 'cost_per_arrival' => 18000],
            ['campaign' => 'Promo enero', 'platform' => 'Meta', 'spend' => 610000, 'visits' => 10, 'arrived' => 10, 'cost_per_arrival' => 61000],
        ]);
});

it('si no ha llegado nadie de ese anuncio, lo que se gastó en él es lo que está en juego', function () {
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración gratis', 'AD1', 180000);
    $this->adSpend($this->ws, '2026-12-01', 'C2', 'Promo enero', 'AD3', 610000);
    ($this->from)('AD1', 10);
    array_map(fn ($visit) => $this->saidMissed($visit), ($this->from)('AD3', 12, 'no_show'));
    $i = ($this->found)();
    expect($i->title)->toBe('«Promo enero» llevó 12 citas y todavía no ha llegado nadie')->and((float) $i->estimated_impact_ws)->toBe(610000.0);
});

it('calla sin una diferencia de verdad, sin el gasto completo y en un negocio sin agenda', function () {
    $this->adSpend($this->ws, '2026-12-01', 'C1', 'Valoración gratis', 'AD1', 180000);
    $this->adSpend($this->ws, '2026-12-01', 'C2', 'Promo enero', 'AD3', 250000);
    ($this->from)('AD1', 10);
    ($this->from)('AD3', 10);
    expect(($this->found)())->toBeNull();
    $this->adSpend($this->ws, '2026-12-02', 'C2', 'Promo enero', 'AD3', 900000);
    $d = AdDestination::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->where('platform', Platform::Meta)->firstOrFail();
    $d->forceFill(['spend_through' => '2026-12-05'])->save();
    expect(($this->found)())->toBeNull();
    $d->forceFill(['spend_through' => '2026-12-14'])->save();
    expect(($this->found)())->not->toBeNull();
});
