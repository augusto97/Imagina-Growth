<?php

use App\Analytics\Ch;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Jobs\RunNightlyIntelligence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/InsightsHelpers.php';

/*
 * 0.84.0, R16 (auditoría de diciembre): lo de la noche (visitas por día, grupos de clientes y recomendaciones) va por
 * pasos. Si uno falla, los demás salen y lo que faltó se intenta otra vez con espera.
 */

beforeEach(function () {
    insightsSetUp($this);
    config(['queue.default' => 'sync']);
});

/** ClickHouse no responde, como cuando se reinicia o se queda sin memoria. */
function nightlyClickHouseDown(): void
{
    config(['igr.clickhouse.url' => 'http://127.0.0.1:1']);
    app()->forgetInstance(Ch::class);
}

function nightlyRun($test, RunNightlyIntelligence $job): void
{
    app()->call([$job, 'handle']);
}

it('con la base de las visitas caída, los grupos de clientes y las demás recomendaciones salen igual, y lo que faltó se repite', function () {
    Queue::fake();
    foreach (range(1, 3) as $i) {
        insightsOrder($this, ['contact_id' => insightsContact($this), 'created_at' => now()->subDays(10 * $i)]);
    }
    nightlyClickHouseDown();
    nightlyRun($this, new RunNightlyIntelligence($this->ws->id));

    expect(DB::table('prediction_runs')->where('workspace_id', $this->ws->id)->where('model', 'rfm')->count())->toBe(1)
        ->and(DB::table('contacts')->where('workspace_id', $this->ws->id)->whereNotNull('rfm_segment')->count())->toBe(3);
    $runs = InsightEngine::runs($this->ws);
    expect($runs['conversion_drop']['status'])->toBe('failed')->and($runs['essential_flow_inactive']['status'])->toBe('ok');

    // Lo que falló (las visitas y las recomendaciones que las usan), en 10 minutos; lo que salió no se repite.
    Queue::assertPushed(RunNightlyIntelligence::class, 1);
    $retry = Queue::pushed(RunNightlyIntelligence::class)->first();
    expect($retry->steps)->toBe(['kpi', 'insights'])
        ->and($retry->round)->toBe(2)
        ->and($retry->detectors)->toContain('conversion_drop')->not->toContain('essential_flow_inactive')
        ->and(now()->diffInMinutes($retry->delay))->toEqualWithDelta(10, 0.2);
});

it('cuando vuelve, el reintento completa la noche y no queda nada pendiente', function () {
    Queue::fake();
    $retry = new RunNightlyIntelligence($this->ws->id, ['kpi', 'insights'], 2, ['conversion_drop']);
    nightlyRun($this, $retry);

    $runs = InsightEngine::runs($this->ws);
    expect($runs)->toHaveKey('conversion_drop')->and($runs['conversion_drop']['status'])->not->toBe('failed')
        ->and(array_keys($runs))->toBe(['conversion_drop'])
        ->and(DB::table('prediction_runs')->where('model', 'rfm')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('agotados los reintentos, el trabajo queda como fallido para que la plataforma lo vea', function () {
    Queue::fake();
    nightlyClickHouseDown();
    $last = new RunNightlyIntelligence($this->ws->id, ['kpi'], count(RunNightlyIntelligence::RETRY_MINUTES) + 1);
    expect(fn () => nightlyRun($this, $last))->toThrow(Exception::class);
    Queue::assertNothingPushed();
});

it('una noche normal no deja reintentos', function () {
    Queue::fake();
    nightlyRun($this, new RunNightlyIntelligence($this->ws->id));
    Queue::assertNothingPushed();
});
