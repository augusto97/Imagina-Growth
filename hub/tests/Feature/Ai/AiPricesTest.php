<?php

use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Intelligence\Ai\Keys\Actions\SyncAiModelPrices;
use App\Domain\Intelligence\Ai\Keys\Jobs\SyncAiModelPricesJob;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiRouting;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

/*
 * 0.71.0 (inteligencia.md §6.1, modulos.md M21): cuánto va del mes con la clave del negocio. Claude se calcula con su
 * precio de la plataforma y OpenRouter dice el costo de cada llamada; OpenAI y Gemini no lo dicen y se estiman con la
 * lista pública de precios (la de OpenRouter, `igr:ai:prices`) o con el precio que escribe el negocio.
 */

beforeEach(function () {
    Cache::flush();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => AiAccess::MIXED,
        'igr-ai.prices.url' => 'https://openrouter.ai/api/v1/models']);
    app()->forgetInstance(AiGateway::class);
});

/** La lista pública de modelos como la devuelve OpenRouter (precios en USD por token, en texto). */
function openRouterModels(): array
{
    return ['data' => [
        ['id' => 'openai/gpt-5.5', 'pricing' => ['prompt' => '0.00000125', 'completion' => '0.00001', 'input_cache_read' => '0.000000125']],
        ['id' => 'openai/gpt-4o', 'pricing' => ['prompt' => '0.0000025', 'completion' => '0.00001']],
        ['id' => 'openai/gpt-4o:extended', 'pricing' => ['prompt' => '0.000006', 'completion' => '0.000018']],
        ['id' => 'google/gemini-3-flash', 'pricing' => ['prompt' => '0.0000003', 'completion' => '0.0000025']],
        ['id' => 'anthropic/claude-sonnet-4.5', 'pricing' => ['prompt' => '0.000003', 'completion' => '0.000015']],
        ['id' => 'openrouter/auto', 'pricing' => ['prompt' => '-1', 'completion' => '-1']],
        ['id' => 'meta-llama/llama-4', 'pricing' => ['prompt' => '0.0000002', 'completion' => '0.0000006']],
        ['id' => 'roto', 'pricing' => 'no'],
    ]];
}

function priceKey($test, string $provider, string $secret, array $models): void
{
    ($test->in)(fn () => AiProviderKey::query()->create(['workspace_id' => $test->ws->id, 'provider' => $provider, 'secret' => $secret,
        'hint' => substr($secret, -4), 'models' => $models, 'status' => 'active', 'checked_at' => now()]));
    AiRouter::forget($test->ws->id);
}

function priceChoice($test, string $provider, string $model): void
{
    $settings = $test->ws->fresh()->settings ?? [];
    data_set($settings, AiRouting::SETTING, ['main' => ['provider' => $provider, 'model' => $model, 'effort' => null], 'fast' => null, 'features' => []]);
    $test->ws->forceFill(['settings' => $settings])->save();
    AiRouter::forget($test->ws->id);
}

function chatOk(int $prompt = 1000, int $completion = 200): array
{
    return ['id' => 'chatcmpl-1', 'model' => 'x', 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Hola']]],
        'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion]];
}

it('trae la lista pública de precios por millón y la reparte por proveedor', function () {
    Http::fake(['openrouter.ai/api/v1/models' => Http::response(openRouterModels())]);

    $this->artisan('igr:ai:prices')->expectsOutputToContain('precios')->assertSuccessful();

    $row = fn (string $provider, string $model) => DB::table('ai_model_prices')->where('provider', $provider)->where('model', $model)->first();
    expect((float) $row('openai', 'gpt-5.5')->input)->toBe(1.25)
        ->and((float) $row('openai', 'gpt-5.5')->output)->toBe(10.0)
        ->and((float) $row('openai', 'gpt-5.5')->cache_read)->toBe(0.125)
        ->and($row('openai', 'gpt-4o')->cache_read)->toBeNull()
        ->and($row('openai', 'gpt-4o:extended'))->toBeNull()
        ->and($row('openrouter', 'openai/gpt-4o:extended'))->not->toBeNull()
        ->and((float) $row('gemini', 'gemini-3-flash')->input)->toBe(0.3)
        ->and((float) $row('anthropic', 'claude-sonnet-4-5')->output)->toBe(15.0)
        ->and($row('openrouter', 'openrouter/auto'))->toBeNull()
        ->and($row('openrouter', 'meta-llama/llama-4'))->not->toBeNull()
        ->and(Cache::get(SyncAiModelPrices::STATUS_KEY)['ok'])->toBeTrue()
        ->and(SyncAiModelPricesJob::stale())->toBeFalse();
});

it('si la lista falla, se queda la última y lo dice', function () {
    DB::table('ai_model_prices')->insert(['provider' => 'openai', 'model' => 'gpt-5.5', 'input' => 1, 'output' => 8, 'synced_at' => now()->subDays(5)]);
    Http::fake(['openrouter.ai/*' => Http::response('caído', 503)]);

    $this->artisan('igr:ai:prices')->expectsOutputToContain('503')->assertFailed();

    expect(DB::table('ai_model_prices')->count())->toBe(1)
        ->and(Cache::get(SyncAiModelPrices::STATUS_KEY))->toMatchArray(['ok' => false, 'count' => 1])
        ->and(SyncAiModelPricesJob::stale())->toBeTrue();

    // Sin URL (como en las pruebas) no se consulta nada.
    config(['igr-ai.prices.url' => '']);
    $this->artisan('igr:ai:prices')->expectsOutputToContain('apagada')->assertFailed();
    Http::assertSentCount(1);
});

it('el precio de un modelo con fecha sale del modelo sin la fecha; el de Claude, de la plataforma', function () {
    DB::table('ai_model_prices')->insert(['provider' => 'openai', 'model' => 'gpt-4o', 'input' => 2.5, 'output' => 10, 'synced_at' => now()]);

    expect(AiPrices::for('openai', 'gpt-4o-2024-08-06'))->toMatchArray(['input' => 2.5, 'output' => 10.0, 'source' => 'list'])
        ->and(AiPrices::for('openai', 'gpt-4o-mini'))->toBeNull()
        ->and(AiPrices::for('anthropic', 'claude-sonnet-5-5'))->toMatchArray(['input' => 2.0, 'output' => 10.0, 'source' => 'platform'])
        ->and(AiPrices::cost(['input' => 2.5, 'output' => 10.0, 'cache_read' => null], 1_000_000, 100_000, 200_000))->toEqual(4.0);
});

it('lo de la clave de OpenAI se estima con la lista y queda con su proveedor', function () {
    DB::table('ai_model_prices')->insert(['provider' => 'openai', 'model' => 'gpt-5.5', 'input' => 1.25, 'output' => 10, 'cache_read' => 0.125, 'synced_at' => now()]);
    priceKey($this, 'openai', 'sk-proj-propia-1234', ['gpt-5.5']);
    priceChoice($this, 'openai', 'gpt-5.5');
    Http::fake(['api.openai.com/v1/chat/completions' => Http::response(chatOk(1000, 200))]);

    app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'copilot', 'Sistema.', 'Hola'));

    $row = DB::table('ai_usage')->where('workspace_id', $this->ws->id)->sole();
    expect($row->source)->toBe('own')->and($row->provider)->toBe('openai')
        ->and((float) $row->cost_usd)->toEqual(0.00325) // 1.000 × 1,25 + 200 × 10, por millón
        ->and(app(AiMeter::class)->spentThisMonth($this->ws->id))->toEqual(0.0);

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/consumption")->assertOk();
    expect($res->json('ai.own.providers.0'))->toMatchArray(['provider' => 'openai', 'label' => 'OpenAI', 'estimated' => true, 'requests' => 1])
        ->and($res->json('ai.own.providers.0.models.0.price'))->toMatchArray(['input' => 1.25, 'output' => 10, 'source' => 'list'])
        ->and($res->json('ai.own.unpriced'))->toBe([])
        ->and($res->json('ai.own.estimated'))->toBeTrue()
        ->and($res->json('ai.platform_usd'))->toEqual(0);
});

it('un modelo de Gemini sin precio queda en cero y se avisa; con el precio del negocio se recalcula el mes', function () {
    priceKey($this, 'gemini', 'AIzaPropia-9999', ['gemini-3-pro']);
    priceChoice($this, 'gemini', 'gemini-3-pro');
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(chatOk(2000, 500))]);

    app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'copilot', 'Sistema.', 'Hola'));
    $this->actingAs($this->owner)->getJson("{$this->api}/consumption")->assertOk()
        ->assertJsonPath('ai.own.unpriced', [['provider' => 'gemini', 'model' => 'gemini-3-pro']])
        ->assertJsonPath('ai.own.providers.0.models.0.price', null);

    $res = $this->actingAs($this->owner)->putJson("{$this->api}/ai/prices", ['provider' => 'gemini', 'model' => 'gemini-3-pro', 'input' => 2, 'output' => 12])
        ->assertOk()->assertJsonPath('recalculated', 1)->assertJsonPath('own.0.model', 'gemini-3-pro');
    expect($res->json('own.0'))->toMatchArray(['provider' => 'gemini', 'input' => 2, 'output' => 12, 'cache_read' => null, 'list' => null])
        ->and((float) DB::table('ai_usage')->where('workspace_id', $this->ws->id)->value('cost_usd'))->toEqual(0.01); // 2.000 × 2 + 500 × 12
    $this->actingAs($this->owner)->getJson("{$this->api}/consumption")->assertOk()
        ->assertJsonPath('ai.own.unpriced', [])->assertJsonPath('ai.own.providers.0.models.0.price.source', 'yours')
        ->assertJsonPath('ai.own_usd', 0.01);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'ai.price_saved')->exists())->toBeTrue();

    // La siguiente llamada ya sale con su precio.
    app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'copilot', 'Sistema.', 'Otra'));
    expect((float) DB::table('ai_usage')->where('workspace_id', $this->ws->id)->sum('cost_usd'))->toEqual(0.02);

    // Quitarlo vuelve a la lista (aquí no hay): el mes vuelve a cero.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/ai/prices", ['provider' => 'gemini', 'model' => 'gemini-3-pro'])->assertOk()->assertJsonPath('own', []);
    expect((float) DB::table('ai_usage')->where('workspace_id', $this->ws->id)->sum('cost_usd'))->toEqual(0.0);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/ai/prices", ['provider' => 'gemini', 'model' => 'gemini-3-pro'])->assertNotFound();
});

it('el precio propio solo es para OpenAI y Gemini, con números válidos y solo quien administra', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->getJson("{$this->api}/ai/prices")->assertOk()->assertJsonPath('can_manage', false);
    $this->actingAs($marketing)->putJson("{$this->api}/ai/prices", ['provider' => 'openai', 'model' => 'gpt-5.5', 'input' => 1, 'output' => 2])->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/prices", ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'input' => 1, 'output' => 2])->assertStatus(422);
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/prices", ['provider' => 'openai', 'model' => 'gpt-5.5', 'input' => -1, 'output' => 2])->assertStatus(422)->assertJsonValidationErrors('input');
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/prices", ['provider' => 'openai', 'model' => 'gpt 5', 'input' => 1, 'output' => 2])->assertStatus(422)->assertJsonValidationErrors('model');

    $settings = $this->ws->fresh()->settings ?? [];
    $many = [];
    for ($i = 0; $i < AiPrices::MAX_OWN; $i++) {
        $many["openai:m{$i}"] = ['input' => 1, 'output' => 1, 'cache_read' => null];
    }
    data_set($settings, AiPrices::SETTING, $many);
    $this->ws->forceFill(['settings' => $settings])->save();
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/prices", ['provider' => 'openai', 'model' => 'otro', 'input' => 1, 'output' => 2])->assertStatus(422)->assertJsonValidationErrors('model');
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/prices", ['provider' => 'openai', 'model' => 'm3', 'input' => 3, 'output' => 4])->assertOk();
});

it('la lista para la calculadora trae Claude, OpenAI y Gemini, y OpenRouter solo con su clave', function () {
    Http::fake(['openrouter.ai/api/v1/models' => Http::response(openRouterModels())]);
    $this->artisan('igr:ai:prices')->assertSuccessful();

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/ai/prices")->assertOk();
    $catalog = collect($res->json('catalog'));
    expect($catalog->where('provider', 'anthropic')->pluck('model'))->toContain('claude-sonnet-5-5')
        ->and($catalog->firstWhere('model', 'claude-sonnet-5-5')['source'])->toBe('platform')
        ->and($catalog->where('provider', 'openai')->pluck('model')->all())->toContain('gpt-5.5')
        ->and($catalog->where('provider', 'gemini')->count())->toBe(1)
        ->and($catalog->where('provider', 'openrouter')->count())->toBe(0)
        ->and($res->json('estimated'))->toBe(['openai', 'gemini'])
        ->and($res->json('synced_at'))->not->toBeNull();

    priceKey($this, 'openrouter', 'sk-or-propia-5555', ['meta-llama/llama-4']);
    $catalog = collect($this->actingAs($this->owner)->getJson("{$this->api}/ai/prices")->json('catalog'));
    expect($catalog->where('provider', 'openrouter')->pluck('model')->all())->toBe(['meta-llama/llama-4']);
});

it('al conectar una clave de OpenAI sin lista de precios, la trae en segundo plano', function () {
    Queue::fake();
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-5.5']]])]);

    $this->actingAs($this->owner)->postJson("{$this->api}/ai/keys", ['provider' => 'openai', 'key' => 'sk-proj-propia-1234'])->assertCreated();

    Queue::assertPushed(SyncAiModelPricesJob::class);
});

it('lo de la plataforma siempre queda como Anthropic y el de una clave de OpenRouter, con su costo real', function () {
    app(AiMeter::class)->record($this->ws->id, 'copilot', 'claude-haiku-5-5', new AiUsage(100, 10, 0, 0, 0.5, 1), false, 'openai');
    app(AiMeter::class)->record($this->ws->id, 'copilot', 'meta-llama/llama-4', new AiUsage(100, 10, 0, 0, 0.2, 1), true, 'openrouter');

    $rows = DB::table('ai_usage')->where('workspace_id', $this->ws->id)->orderBy('source')->get();
    expect($rows->pluck('provider')->all())->toBe(['openrouter', 'anthropic'])->and($rows->pluck('source')->all())->toBe(['own', 'platform']);
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/consumption")->assertOk();
    expect($res->json('ai.own.providers.0'))->toMatchArray(['provider' => 'openrouter', 'estimated' => false, 'cost_usd' => 0.2])
        ->and($res->json('ai.own.providers.0.models.0.price'))->toBeNull()
        ->and($res->json('ai.own.estimated'))->toBeFalse()
        ->and($res->json('ai.platform_usd'))->toEqual(0.5)
        ->and($res->json('history.5.ai_own_usd'))->toEqual(0.2);
});
