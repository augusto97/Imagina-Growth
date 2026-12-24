<?php

use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Support\AdVisitsFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Las citas del mes en el reporte de la agencia (0.94.0, docs/diseno/para-la-agencia.md §4): cuántas se agendaron, cuántas personas llegaron,
 * cuánto costó cada una y cuál anuncio las trae por menos, con las mismas cifras de «Del anuncio a la venta».
 */

uses(AdVisitsFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 08:30:00', 'America/Bogota'));
    Storage::fake('local');
    config(['igr.analytics.cache' => false]);
    $this->w = AgencyWorld::make($this);
    $this->come = function (Workspace $ws, string $ad, int $n, string $status = 'completed', string $day = '2026-11-10'): void {
        foreach (range(1, $n) as $i) {
            $c = $this->visitContact($ws, "{$ad}-{$status}-{$i}");
            $this->adChat($c, $ad, $day.' 14:00:00');
            $this->visit($c, $day.' 15:00:00', ['status' => $status]);
        }
    };
    $this->html = fn ($report) => view('agency.monthly-report-pdf', ['report' => $report, 'facts' => (array) $report->facts,
        'brand' => app(Branding::class)->for($this->w->a), 'logo' => null, 'barColor' => '#4F46E5'])->render();
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('dice cuántas personas llegaron, lo que costó cada una y cuál anuncio las trae por menos', function () {
    FakeAiGateway::install()->failWith('provider');
    $ws = $this->w->a;
    $this->visitService($ws);
    $this->coveredMeta($ws);
    $this->adSpend($ws, '2026-11-10', 'C1', 'Valoración gratis', 'AD1', 180000);
    $this->adSpend($ws, '2026-11-10', 'C2', 'Promo enero', 'AD3', 610000);
    ($this->come)($ws, 'AD1', 10);
    ($this->come)($ws, 'AD3', 10);
    ($this->come)($ws, 'AD1', 4, day: '2026-10-10');

    $report = app(MonthlyReports::class)->generate($ws, MonthlyReports::lastMonth($ws));
    $visits = $report->facts['citas'];
    expect($visits)->toMatchArray(['agendadas' => 20, 'llegaron' => 20, 'por_venir' => 0, 'sin_marcar' => 0, 'de_anuncios' => 20, 'gasto_en_anuncios' => 790000, 'costo_por_persona' => 39500,
        'frase' => '«Valoración gratis» trae cada persona que llega por $18.000; «Promo enero», por $61.000.'])
        ->and($visits['mes_anterior'])->toEqual(['agendadas' => 4, 'llegaron' => 4, 'costo_por_persona' => null])
        ->and($visits['anuncios'][0])->toEqual(['nombre' => 'Valoración gratis', 'red' => 'Meta', 'gasto' => 180000, 'citas' => 10, 'llegaron' => 10, 'costo_por_persona' => 18000])
        ->and($report->summary)->toContain('«Valoración gratis» trae cada persona que llega por $18.000')
        ->and(json_encode($report->facts))->not->toContain('AD1-'); // ninguna persona por su nombre

    expect(($this->html)($report))->toContain('Tus citas del mes')->toContain('Costo por persona que llegó')->toContain('$39.500')
        ->toContain('«Valoración gratis» trae cada persona que llega por $18.000; «Promo enero», por $61.000.')->toContain('Valoración gratis')->toContain('$18.000');
});

it('sin gasto conocido dice las personas y no inventa cuánto costó cada una', function () {
    FakeAiGateway::install()->failWith('provider');
    $ws = $this->w->a;
    ($this->come)($ws, 'AD1', 5);
    ($this->come)($ws, 'AD1', 1, 'booked', '2026-11-30'); // es para diciembre: no faltó
    $report = app(MonthlyReports::class)->generate($ws, MonthlyReports::lastMonth($ws));

    expect($report->facts['citas'])->toMatchArray(['agendadas' => 6, 'llegaron' => 5, 'por_venir' => 1, 'gasto_en_anuncios' => null, 'costo_por_persona' => null, 'frase' => 'Se agendaron 6 citas y llegaron 5 personas.', 'mes_anterior' => null]);
    expect(($this->html)($report))->toContain('1 todavía no llega a su fecha')->toContain('Sale con el gasto de tus anuncios y al menos tres personas que llegaron.');
});

it('un negocio sin agenda, o sin citas en el mes, lo recibe como siempre', function () {
    FakeAiGateway::install()->failWith('provider');
    $without = app(MonthlyReports::class)->generate($this->w->b, MonthlyReports::lastMonth($this->w->b));
    $this->visitService($this->w->a);
    $empty = app(MonthlyReports::class)->generate($this->w->a, MonthlyReports::lastMonth($this->w->a));

    expect($without->facts)->not->toHaveKey('citas')->and($empty->facts)->not->toHaveKey('citas')
        ->and(($this->html)($empty))->not->toContain('Tus citas del mes');
});
