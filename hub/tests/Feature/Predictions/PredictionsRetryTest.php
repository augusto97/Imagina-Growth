<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Predictions\Actions\RunPredictions;
use App\Domain\Intelligence\Predictions\Jobs\RunPredictionsJob;
use App\Domain\Intelligence\Predictions\Models\PredictionRun;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * 0.84.0, R17 (auditoría de diciembre): si el servicio de predicciones falla el domingo, se intenta otra vez solo lo que
 * falló, lo que ya se sabía sigue valiendo, y «Volver a entrenar» dice la verdad.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->api = "/api/w/{$this->ws->publicId()}/predictions";
    config(['igr-predictions.ml.token' => 'tok', 'igr-predictions.ml.url' => 'http://ml.test',
        'igr-predictions.thresholds.clv_customers' => 1, 'igr-predictions.thresholds.clv_history_months' => 1, 'igr-predictions.thresholds.heuristic_repeat_customers' => 1]);
    // Ana compró tres veces, cada 30 días, y lleva 200 sin comprar: por reglas sería riesgo alto.
    $this->ana = retryIn($this, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'country' => 'CO', 'churn_band' => 'low', 'p_alive' => 0.8, 'predicted_clv_12m_ws' => 555000]));
    foreach ([260, 230, 200] as $daysAgo) {
        $at = now()->subDays($daysAgo);
        DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => Str::random(8),
            'contact_id' => $this->ana->id, 'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => 100000, 'total_ws' => 100000, 'created_at' => $at, 'updated_at' => $at]);
    }
});

function retryIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function retryRun($test, string $model, string $status, int $daysAgo, array $metrics = []): void
{
    PredictionRun::query()->withoutGlobalScopes()->create(['workspace_id' => $test->ws->id, 'model' => $model, 'trained_at' => now()->subDays($daysAgo), 'status' => $status, 'metrics' => $metrics]);
}

function retryHandle(RunPredictionsJob $job): void
{
    app()->call([$job, 'handle']);
}

/** El servicio de predicciones de mentira: responde 502 mientras `$test->mlUp` sea falso. */
function retryMl($test, bool $up): void
{
    $test->mlUp = $up;
    if (isset($test->mlFaked)) {
        return;
    }
    $test->mlFaked = true;
    Http::fake(['ml.test/*' => fn (HttpRequest $request) => ! $test->mlUp ? Http::response('caído', 502) : Http::response([
        'params' => [], 'validation' => ['purchases' => ['predicted_total' => 41.0, 'actual_total' => 40.0, 'error_pct' => 2.5, 'mae' => 0.4, 'correlation' => 0.62]],
        'predictions' => array_map(fn (array $row) => ['id' => $row[0], 'p_alive' => 0.9, 'exp_90' => 0.8, 'exp_365' => 2.5, 'clv' => 300000], json_decode($request->body(), true)['full']['customers']),
    ])]);
}

it('si el servicio falla, lo de la semana pasada sigue valiendo y se repite solo lo que falló', function () {
    retryRun($this, 'churn', 'completed', 7, ['auc' => 0.8]);
    retryRun($this, 'clv', 'completed', 7, ['purchases' => ['error_pct' => 2.5, 'correlation' => 0.62, 'predicted_total' => 41, 'actual_total' => 40]]);
    retryMl($this, false);
    Queue::fake();
    retryHandle(new RunPredictionsJob($this->ws->id, true));

    // Ni «—» ni bandas por reglas: siguen las del domingo pasado, con su fecha y el aviso.
    expect(DB::table('contacts')->where('id', $this->ana->id)->value('churn_band'))->toBe('low');
    $models = collect($this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('models'))->keyBy('key');
    foreach (['churn', 'clv'] as $key) {
        expect($models[$key]['status'])->toBe('completed')
            ->and($models[$key]['trained_at'])->toStartWith(now()->subDays(7)->toDateString())
            ->and($models[$key]['failed_at'])->toStartWith(now()->toDateString())
            ->and($models[$key]['ready'])->toBeNull();
    }
    expect($models['edno']['failed_at'])->toBeNull();

    Queue::assertPushed(RunPredictionsJob::class, 1);
    $retry = Queue::pushed(RunPredictionsJob::class)->first();
    expect($retry->train)->toBeTrue()->and($retry->only)->toBe(['lifetime'])->and($retry->round)->toBe(2)
        ->and(now()->diffInMinutes($retry->delay))->toEqualWithDelta(15, 0.2);

    // Vuelve el servicio: el reintento las pone al día y no deja otro.
    Queue::fake();
    retryMl($this, true);
    retryHandle($retry);
    expect(DB::table('contacts')->where('id', $this->ana->id)->value('p_alive'))->toEqual(0.9)
        ->and(collect($this->getJson($this->api)->json('models'))->firstWhere('key', 'clv')['failed_at'])->toBeNull();
    Queue::assertNothingPushed();
});

it('el error técnico de una que falló queda para el registro: la pantalla no lo muestra', function () {
    $broken = true;
    DB::listen(function (QueryExecuted $query) use (&$broken) {
        if ($broken && str_contains($query->sql, '`products`')) {
            $broken = false;
            throw new RuntimeException("SQLSTATE[42S22]: Unknown column 'x' (ana.perez@correo.co)");
        }
    });
    expect(app(RunPredictions::class)->handle($this->ws, false, ['price_band'])['price_band'])->toBe('failed');
    $metrics = PredictionRun::latestByModel($this->ws->id)['price_band']->metrics;
    expect($metrics['error'])->toContain('SQLSTATE')->not->toContain('ana.perez@correo.co')->and($metrics)->not->toHaveKey('reason');

    // Tampoco el de las corridas de antes, que lo guardaban como motivo.
    retryRun($this, 'next_product', 'failed', 0, ['reason' => 'SQLSTATE[HY000]: General error']);
    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    $models = collect($res->json('models'))->keyBy('key');
    expect($models['price_band']['status'])->toBe('failed')->and($models['price_band']['reason'])->toBeNull()
        ->and($models['next_product']['status'])->toBe('failed')->and($models['next_product']['reason'])->toBeNull()
        ->and($res->getContent())->not->toContain('SQLSTATE');
});

it('sin una corrida buena reciente, el riesgo sale de los días sin comprar, como siempre', function () {
    retryRun($this, 'churn', 'completed', PredictionRun::KEEP_DAYS + 1, ['auc' => 0.8]);
    retryMl($this, false);
    Queue::fake();
    retryHandle(new RunPredictionsJob($this->ws->id, true));
    expect(DB::table('contacts')->where('id', $this->ana->id)->value('churn_band'))->toBe('high');
});

it('agotados los reintentos, la noche siguiente vuelve a entrenar sin esperar al domingo', function () {
    retryMl($this, false);
    Queue::fake();
    retryHandle(new RunPredictionsJob($this->ws->id, true, ['lifetime'], count(RunPredictionsJob::RETRY_MINUTES) + 1));
    Queue::assertNothingPushed();
    expect(PredictionRun::latestByModel($this->ws->id)['clv']->status)->toBe('failed');

    retryMl($this, true);
    retryHandle(new RunPredictionsJob($this->ws->id));
    expect(PredictionRun::latestByModel($this->ws->id)['clv']->status)->toBe('completed');

    // Ya entrenado, la noche no entrena de más.
    retryHandle(new RunPredictionsJob($this->ws->id));
    expect(PredictionRun::query()->withoutGlobalScopes()->where('model', 'clv')->count())->toBe(2);
});

it('sin el servicio instalado no hay nada que repetir', function () {
    config(['igr-predictions.ml.token' => '']);
    Queue::fake();
    retryHandle(new RunPredictionsJob($this->ws->id, true));
    Queue::assertNothingPushed();
});

it('la corrida de la noche no tapa el entrenamiento del domingo', function () {
    Queue::fake();
    RunPredictionsJob::dispatch($this->ws->id);
    RunPredictionsJob::dispatch($this->ws->id);
    RunPredictionsJob::dispatch($this->ws->id, true);
    RunPredictionsJob::dispatch($this->ws->id, true, ['lifetime']);
    Queue::assertPushed(RunPredictionsJob::class, 3);
    expect(Queue::pushed(RunPredictionsJob::class)->map(fn (RunPredictionsJob $j) => [$j->train, $j->only])->all())->toBe([[false, []], [true, []], [true, ['lifetime']]]);
});

it('«Volver a entrenar» dice si quedó en cola o si ya se estaban calculando, y la pantalla lo sabe', function () {
    Queue::fake();
    $this->actingAs($this->owner);
    expect($this->getJson($this->api)->assertOk()->json('running'))->toBeNull();
    $this->postJson("{$this->api}/run", ['train' => true])->assertStatus(202)->assertExactJson(['queued' => true]);
    $this->postJson("{$this->api}/run", ['train' => true])->assertStatus(202)->assertExactJson(['queued' => false]);
    Queue::assertPushed(RunPredictionsJob::class, 1);
    expect($this->getJson($this->api)->json('running'))->toBe('train');

    $this->postJson("{$this->api}/run")->assertStatus(202)->assertExactJson(['queued' => true]);
    // Solo quedó en el historial lo que se hizo.
    expect(DB::table('audit_logs')->where('action', 'predictions.run')->count())->toBe(2);
});
