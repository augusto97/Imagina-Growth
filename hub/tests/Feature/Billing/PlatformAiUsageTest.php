<?php

use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * 0.71.0 (modulos.md M21): Plataforma → IA. Lo que se le paga al proveedor de IA en el mes (la clave de la plataforma),
 * la proyección al cierre, lo de cada cliente frente a su tope y a su plan, y lo que gastaron con sus propias claves.
 */

beforeEach(function () {
    Cache::flush();
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'));
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => AiAccess::MIXED]);
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->other = $this->workspaceFor($this->userWith2fa(), 'Café Manizales');
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio']);
});

/** Una fila de `ai_usage` como la deja el medidor. */
function platformAiRow(Workspace $ws, string $date, string $feature, string $model, float $cost, int $requests, string $source = 'platform', string $provider = 'anthropic'): void
{
    DB::table('ai_usage')->insert(['workspace_id' => $ws->id, 'date' => $date, 'feature' => $feature, 'model' => $model, 'source' => $source,
        'provider' => $provider, 'requests' => $requests, 'tokens_in' => $requests * 100, 'tokens_out' => $requests * 10, 'cost_usd' => $cost]);
}

function platformAiKey(Workspace $ws, string $provider, string $status = 'active'): void
{
    app(CurrentWorkspace::class)->run($ws, fn () => AiProviderKey::query()->create(['workspace_id' => $ws->id, 'provider' => $provider,
        'secret' => 'clave-propia-'.$provider.'-0000', 'hint' => '0000', 'models' => [], 'status' => $status, 'checked_at' => now()]));
}

it('solo quien administra la plataforma ve el consumo de IA y actualiza los precios', function () {
    $this->getJson('/api/platform/ai-usage')->assertUnauthorized();
    $this->actingAs($this->owner)->getJson('/api/platform/ai-usage')->assertForbidden();
    $this->actingAs($this->owner)->postJson('/api/platform/ai-prices/sync')->assertForbidden();
});

it('dice cuánto se le paga al proveedor en el mes, la proyección, cada cliente y las claves propias', function () {
    platformAiRow($this->ws, '2026-12-02', 'copilot', 'claude-sonnet-5-5', 3.0, 10);
    platformAiRow($this->ws, '2026-12-09', 'inbound_classifier', 'claude-haiku-5-5', 1.0, 50);
    platformAiRow($this->ws, '2026-12-05', 'copilot', 'gpt-5.5', 2.0, 4, 'own', 'openai');
    platformAiRow($this->ws, '2026-11-20', 'copilot', 'claude-sonnet-5-5', 5.0, 15);
    platformAiRow($this->other, '2026-12-03', 'copilot', 'claude-sonnet-5-5', 6.0, 20);
    platformAiRow($this->other, '2026-12-04', 'sales_agent', 'gemini-3-flash', 0.5, 8, 'own', 'gemini');
    platformAiKey($this->ws, 'openai');
    platformAiKey($this->other, 'gemini', 'error');
    DB::table('fx_rates')->insert(['date' => '2026-12-01', 'base' => 'USD', 'quote' => 'COP', 'rate' => 4000, 'source' => 'open.er-api.com', 'fetched_at' => now()]);

    $res = $this->actingAs($this->admin)->getJson('/api/platform/ai-usage')->assertOk();

    // La factura del mes (solo la clave de la plataforma) y al ritmo que va: 9 días y medio de 31 (es mediodía).
    expect($res->json('month'))->toBe('2026-12')->and($res->json('current'))->toBeTrue()
        ->and($res->json('days'))->toBe(['elapsed' => 10, 'total' => 31])
        ->and($res->json('months.0'))->toBe('2026-12')->and($res->json('months'))->toHaveCount(12)
        ->and($res->json('access'))->toMatchArray(['enabled' => true, 'billing' => AiAccess::MIXED, 'platform_pays' => true, 'key_configured' => true])
        ->and($res->json('bill'))->toMatchArray(['provider' => 'Anthropic (Claude)', 'spent_usd' => 10, 'projected_usd' => 32.63, 'previous_usd' => 5,
            'cop' => 40000, 'projected_cop' => 130520, 'requests' => 80])
        ->and($res->json('models.0'))->toMatchArray(['model' => 'claude-sonnet-5-5', 'cost_usd' => 9, 'requests' => 30])
        ->and($res->json('models'))->toHaveCount(2)
        ->and($res->json('features.0'))->toMatchArray(['feature' => 'copilot', 'cost_usd' => 9])
        ->and(collect($res->json('by_day'))->pluck('date')->all())->toBe(['2026-12-02', '2026-12-03', '2026-12-09']);

    // Cada cliente: lo de la plataforma frente a su tope y su plan, y lo de su clave aparte.
    expect($res->json('clients.total'))->toBe(2);
    [$first, $second] = $res->json('clients.list');
    $budget = app(AiMeter::class)->budgetFor($this->ws->fresh());
    $price = (float) DB::table('plans')->where('id', 'tienda_inicio')->value('price_usd');
    expect($first)->toMatchArray(['id' => $this->other->publicId(), 'name' => 'Café Manizales', 'platform_usd' => 6, 'own_usd' => 0.5, 'own_providers' => ['gemini']])
        ->and($second)->toMatchArray(['id' => $this->ws->publicId(), 'platform_usd' => 4, 'platform_requests' => 60, 'projected_usd' => 13.05,
            'own_usd' => 2, 'own_requests' => 4, 'own_providers' => ['openai'], 'budget_usd' => round($budget, 2),
            'pct' => $budget > 0 ? (int) floor(400 / $budget) : null, 'plan_pct' => $price > 0 ? (int) round(400 / $price) : null])
        ->and($second['plan']['price_usd'])->toEqual($price)
        ->and($second['account']['id'])->toBe($this->ws->account->publicId());

    // Las claves propias: lo paga cada negocio en su proveedor; aquí solo se cuenta.
    $own = collect($res->json('own.providers'))->keyBy('provider');
    expect($res->json('own.usd'))->toEqual(2.5)->and($res->json('own.workspaces'))->toBe(2)
        ->and($own['openai'])->toMatchArray(['keys' => 1, 'errors' => 0, 'usd' => 2, 'requests' => 4])
        ->and($own['gemini'])->toMatchArray(['keys' => 1, 'errors' => 1, 'usd' => 0.5])
        ->and($own['anthropic'])->toMatchArray(['keys' => 0, 'usd' => 0]);

    // Seis meses y los precios con que se calcula.
    expect(collect($res->json('history'))->pluck('month')->all())->toBe(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'])
        ->and($res->json('history.5'))->toEqual(['month' => '2026-12', 'platform_usd' => 10, 'own_usd' => 2.5])
        ->and($res->json('history.4.platform_usd'))->toEqual(5)
        ->and(collect($res->json('prices.claude'))->firstWhere('model', 'claude-sonnet-5-5'))->toMatchArray(['input' => 2, 'output' => 10])
        ->and($res->json('prices.list'))->toMatchArray(['count' => 0, 'synced_at' => null, 'ok' => null]);
});

it('un mes cerrado no se proyecta y un mes fuera de la lista vuelve al actual', function () {
    platformAiRow($this->ws, '2026-11-20', 'copilot', 'claude-sonnet-5-5', 5.0, 15);
    platformAiRow($this->ws, '2026-10-02', 'copilot', 'claude-sonnet-5-5', 2.0, 5);

    $this->actingAs($this->admin)->getJson('/api/platform/ai-usage?month=2026-11')->assertOk()
        ->assertJsonPath('month', '2026-11')->assertJsonPath('current', false)
        ->assertJsonPath('days', ['elapsed' => 30, 'total' => 30])
        ->assertJsonPath('bill.projected_usd', null)->assertJsonPath('bill.previous_usd', 2)
        ->assertJsonPath('clients.list.0.projected_usd', null);
    $this->actingAs($this->admin)->getJson('/api/platform/ai-usage?month=2020-01')->assertOk()->assertJsonPath('month', '2026-12');
    $this->actingAs($this->admin)->getJson('/api/platform/ai-usage?month=diciembre')->assertStatus(422);

    // Los primeros días del mes no se proyecta (muy poco para saber el ritmo).
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00:00', 'UTC'));
    platformAiRow($this->ws, '2026-12-01', 'copilot', 'claude-sonnet-5-5', 1.0, 3);
    $this->actingAs($this->admin)->getJson('/api/platform/ai-usage')->assertOk()
        ->assertJsonPath('bill.spent_usd', 1)->assertJsonPath('bill.projected_usd', null);
});

it('«Actualizar precios» trae la lista pública ya y dice si falló', function () {
    config(['igr-ai.prices.url' => 'https://openrouter.ai/api/v1/models']);
    Http::fake(['openrouter.ai/api/v1/models' => Http::sequence()
        ->push(['data' => [['id' => 'openai/gpt-5.5', 'pricing' => ['prompt' => '0.00000125', 'completion' => '0.00001']]]])
        ->push('caído', 503),
    ]);

    $this->actingAs($this->admin)->postJson('/api/platform/ai-prices/sync')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('count', 2);
    $this->actingAs($this->admin)->getJson('/api/platform/ai-usage')->assertOk()
        ->assertJsonPath('prices.list.count', 2)->assertJsonPath('prices.list.ok', true);

    $this->actingAs($this->admin)->postJson('/api/platform/ai-prices/sync')->assertStatus(502)->assertJsonPath('ok', false)->assertJsonPath('count', 2);
    $this->actingAs($this->admin)->getJson('/api/platform/ai-usage')->assertOk()
        ->assertJsonPath('prices.list.ok', false)->assertJsonPath('prices.list.count', 2);
});
