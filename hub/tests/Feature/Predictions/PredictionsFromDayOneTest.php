<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Jobs\ProcessImportedHistory;
use App\Domain\Intelligence\Predictions\Jobs\RunPredictionsJob;
use App\Domain\Intelligence\Predictions\Models\PredictionRun;
use App\Domain\Intelligence\Predictions\Support\PredictionSchedule;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Predicciones desde el primer día (0.33.0, revisión de módulos R12): se calculan al terminar la importación, la
 * pantalla dice cuándo estará lista cada una y ofrece prender la estrategia que las usa.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->api = "/api/w/{$this->ws->publicId()}/predictions";
});

function dayOneContact($test): Contact
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Ana', 'country' => 'CO']));
}

function dayOneOrder($test, Contact $c, int $daysAgo): void
{
    $id = strtoupper((string) Str::ulid());
    $at = now()->subDays($daysAgo);
    DB::table('orders')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => Str::random(8),
        'contact_id' => $c->id, 'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => 100000, 'total_ws' => 100000,
        'channel_last' => 'direct', 'created_at' => $at, 'updated_at' => $at, 'paid_at' => $at]);
    DB::table('order_items')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'order_id' => $id, 'external_item_id' => Str::random(6),
        'external_product_id' => '88', 'name' => 'Pintura', 'category_ids' => json_encode(['pinturas']), 'qty' => 1, 'unit_price' => 100000, 'line_total' => 100000]);
    DB::table('contacts')->where('id', $c->id)->increment('orders_count');
}

function dayOneBackfill($test, string $status, CarbonImmutable $reportedAt): void
{
    DB::table('sites')->where('id', $test->site->id)->update(['backfill_state' => json_encode(['status' => $status, 'reported_at' => $reportedAt->toIso8601String()])]);
}

/** @return array<string, array<string, mixed>> los modelos de GET predictions por clave */
function dayOneModels($response): array
{
    return collect($response->json('models'))->keyBy('key')->all();
}

it('al terminar la importación calcula las predicciones básicas sin esperar a la noche y entrena el valor futuro en su cola', function () {
    config(['igr-predictions.compute_after_import' => true, 'igr-predictions.thresholds.heuristic_repeat_customers' => 1, 'igr-predictions.thresholds.edno_repeat_customers' => 2,
        'igr-predictions.ml.token' => 'tok', 'igr-predictions.ml.url' => 'http://ml.test']);
    $ana = dayOneContact($this);
    $luis = dayOneContact($this);
    foreach ([120, 90, 60] as $d) {
        dayOneOrder($this, $ana, $d);
    }
    foreach ([150, 100] as $d) {
        dayOneOrder($this, $luis, $d);
    }
    Queue::fake([RunPredictionsJob::class]);

    ProcessImportedHistory::dispatchSync($this->ws->id);

    $runs = PredictionRun::latestByModel($this->ws->id);
    expect($runs['churn']->status)->toBe('heuristic')
        ->and($runs['edno']->status)->toBe('completed')
        ->and($runs)->toHaveKeys(['affinity', 'next_product', 'price_band', 'best_hour', 'engagement'])
        ->and(DB::table('contacts')->where('id', $ana->id)->value('churn_band'))->not->toBeNull()
        ->and(DB::table('contacts')->where('id', $ana->id)->value('expected_next_order_at'))->not->toBeNull();
    // El valor futuro se entrena con el servicio de predicciones, en su propia cola (no en la de la importación).
    Queue::assertPushed(RunPredictionsJob::class, fn (RunPredictionsJob $j) => $j->train && $j->only === ['lifetime'] && $j->workspaceIdValue === $this->ws->id);
});

it('sin el servicio de predicciones no encola el entrenamiento, y apagado no calcula nada al importar', function () {
    config(['igr-predictions.compute_after_import' => true, 'igr-predictions.ml.token' => null]);
    dayOneOrder($this, dayOneContact($this), 30);
    Queue::fake([RunPredictionsJob::class]);

    ProcessImportedHistory::dispatchSync($this->ws->id);
    Queue::assertNotPushed(RunPredictionsJob::class);
    expect(PredictionRun::latestByModel($this->ws->id))->toHaveKey('churn');

    $other = $this->workspaceFor($this->userWith2fa());
    config(['igr-predictions.compute_after_import' => false]);
    ProcessImportedHistory::dispatchSync($other->id);
    expect(PredictionRun::latestByModel($other->id))->toBe([]);
});

it('dice cuándo estará lista cada predicción: al terminar la importación, en minutos, con más datos o en la próxima corrida', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-09 15:00:00', 'UTC')); // miércoles
    config(['igr-predictions.ml.token' => null]);

    // Importando: todas esperan a que termine.
    dayOneBackfill($this, 'running', CarbonImmutable::now());
    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect($res->json('schedule.importing'))->toBeTrue()
        ->and(collect($res->json('models'))->pluck('ready.when')->unique()->values()->all())->toBe(['after_import']);

    // Terminó hace media hora y todavía no hay corridas: se está calculando.
    dayOneBackfill($this, 'completed', CarbonImmutable::now()->subMinutes(30));
    $models = dayOneModels($this->actingAs($this->owner)->getJson($this->api)->assertOk());
    expect($models['churn']['ready'])->toBe(['when' => 'soon'])->and($models['clv']['ready'])->toBe(['when' => 'soon']);

    // Horas después, con corridas: lista, le faltan datos, necesita el servicio o la próxima corrida.
    dayOneBackfill($this, 'completed', CarbonImmutable::now()->subHours(5));
    PredictionRun::record($this->ws->id, 'churn', 'heuristic', ['contacts' => 80]);
    PredictionRun::record($this->ws->id, 'edno', 'insufficient_data', ['reason' => 'x', 'repeat_customers' => 120]);
    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    $models = dayOneModels($res);
    expect($models['churn']['ready'])->toBeNull()
        ->and($models['edno']['ready'])->toBe(['when' => 'more_data', 'need' => 300, 'have' => 120])
        ->and($models['clv']['ready'])->toBe(['when' => 'service'])
        ->and($models['affinity']['ready'])->toBe(['when' => 'at', 'at' => '2026-12-10T03:40:00+00:00'])
        ->and($res->json('schedule.importing'))->toBeFalse()
        ->and($res->json('schedule.next_nightly_at'))->toBe('2026-12-10T03:40:00+00:00')
        ->and($res->json('schedule.next_training_at'))->toBe('2026-12-13T04:20:00+00:00');

    // Con el servicio: el valor futuro, el domingo; sin clientes suficientes, cuántos le faltan y cuántos meses.
    config(['igr-predictions.ml.token' => 'tok', 'igr-predictions.ml.url' => 'http://ml.test']);
    expect(dayOneModels($this->actingAs($this->owner)->getJson($this->api))['clv']['ready'])->toBe(['when' => 'at', 'at' => '2026-12-13T04:20:00+00:00']);
    PredictionRun::record($this->ws->id, 'clv', 'insufficient_data', ['reason' => 'x', 'customers' => 40, 'history_months' => 7]);
    expect(dayOneModels($this->actingAs($this->owner)->getJson($this->api))['clv']['ready'])
        ->toBe(['when' => 'more_data', 'need' => 500, 'have' => 40, 'need_months' => 12, 'have_months' => 7]);
});

it('las próximas corridas siguen el horario del programador', function () {
    $at = fn (string $now) => CarbonImmutable::parse($now, 'UTC');
    expect(PredictionSchedule::nextNightly($at('2026-12-09 03:39:00'))->toIso8601String())->toBe('2026-12-09T03:40:00+00:00')
        ->and(PredictionSchedule::nextNightly($at('2026-12-09 03:40:00'))->toIso8601String())->toBe('2026-12-10T03:40:00+00:00')
        // Domingo antes de la hora: hoy; después: el domingo siguiente.
        ->and(PredictionSchedule::nextTraining($at('2026-12-13 04:00:00'))->toIso8601String())->toBe('2026-12-13T04:20:00+00:00')
        ->and(PredictionSchedule::nextTraining($at('2026-12-13 05:00:00'))->toIso8601String())->toBe('2026-12-20T04:20:00+00:00')
        ->and(PredictionSchedule::nextTraining($at('2026-12-12 23:00:00'))->toIso8601String())->toBe('2026-12-13T04:20:00+00:00');
});

it('ofrece la estrategia que pone a trabajar cada predicción y cada atajo de grupo', function () {
    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    $strategies = $res->json('strategies');
    expect($strategies['churn']['key'])->toBe('winback')
        ->and($strategies['high_value_at_risk']['key'])->toBe('winback')
        ->and($strategies['edno']['key'])->toBe('replenishment')
        ->and($strategies['buying_soon']['key'])->toBe('replenishment')
        ->and($strategies['next_product']['key'])->toBe('cross_sell')
        ->and($strategies['churn']['name'])->toBeString()->not->toBe('winback')
        ->and($strategies['churn']['promise'])->toBeString()->not->toBe('')
        ->and($strategies['churn']['on'])->toBeFalse()
        ->and($strategies)->not->toHaveKey('disengaged');
});
