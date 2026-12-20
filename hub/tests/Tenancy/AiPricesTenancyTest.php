<?php

use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * Precios de los modelos y consumo con la clave propia (0.71.0) entre espacios de trabajo: el precio que A escribe no se
 * ve ni se usa en B, recalcular el mes en B no toca las filas de A y el consumo de B no trae nada de A. El panel de la
 * plataforma (que sí lee todo) no lo abre el dueño de un negocio.
 */

beforeEach(function () {
    Cache::flush();
    $this->ownerA = $this->userWith2fa();
    $this->wsA = $this->workspaceFor($this->ownerA, 'Tienda A');
    $this->ownerB = $this->userWith2fa();
    $this->wsB = $this->workspaceFor($this->ownerB, 'Tienda B');
    foreach ([[$this->wsA, 0.3], [$this->wsB, 0.0]] as [$ws, $cost]) {
        DB::table('ai_usage')->insert(['workspace_id' => $ws->id, 'date' => now()->toDateString(), 'feature' => 'copilot', 'model' => 'gemini-3-pro',
            'source' => 'own', 'provider' => 'gemini', 'requests' => 2, 'tokens_in' => 1000, 'tokens_out' => 500, 'cost_usd' => $cost]);
    }
});

test('el precio de A no se ve ni se usa en B, y recalcular en B no toca a A', function () {
    $apiA = "/api/w/{$this->wsA->publicId()}";
    $apiB = "/api/w/{$this->wsB->publicId()}";

    $this->actingAs($this->ownerA)->putJson("{$apiA}/ai/prices", ['provider' => 'gemini', 'model' => 'gemini-3-pro', 'input' => 100, 'output' => 200])
        ->assertOk()->assertJsonPath('recalculated', 1);
    expect((float) DB::table('ai_usage')->where('workspace_id', $this->wsA->id)->value('cost_usd'))->toEqual(0.2) // 1.000 × 100 + 500 × 200
        ->and((float) DB::table('ai_usage')->where('workspace_id', $this->wsB->id)->value('cost_usd'))->toEqual(0.0)
        ->and(AiPrices::for('gemini', 'gemini-3-pro', $this->wsB->fresh()->settings))->toBeNull();

    $this->actingAs($this->ownerB)->getJson("{$apiB}/ai/prices")->assertOk()->assertJsonPath('own', []);
    $this->actingAs($this->ownerB)->getJson("{$apiB}/consumption")->assertOk()
        ->assertJsonPath('ai.own_usd', 0.0)->assertJsonPath('ai.own.unpriced', [['provider' => 'gemini', 'model' => 'gemini-3-pro']])
        ->assertJsonPath('ai.own.providers.0.models.0.price', null);
    // B no puede quitar el precio de A (no existe en B).
    $this->actingAs($this->ownerB)->deleteJson("{$apiB}/ai/prices", ['provider' => 'gemini', 'model' => 'gemini-3-pro'])->assertNotFound();

    $this->actingAs($this->ownerB)->putJson("{$apiB}/ai/prices", ['provider' => 'gemini', 'model' => 'gemini-3-pro', 'input' => 1, 'output' => 2])
        ->assertOk()->assertJsonPath('recalculated', 1);
    expect((float) DB::table('ai_usage')->where('workspace_id', $this->wsA->id)->value('cost_usd'))->toEqual(0.2)
        ->and((float) DB::table('ai_usage')->where('workspace_id', $this->wsB->id)->value('cost_usd'))->toEqual(0.002)
        ->and(AiPrices::own($this->wsA->fresh()->settings)['gemini:gemini-3-pro']['input'])->toEqual(100.0);

    // A no ve el consumo de B ni B el de A; nadie de un negocio abre el panel de la plataforma.
    $this->actingAs($this->ownerA)->getJson("{$apiB}/ai/prices")->assertNotFound();
    $this->actingAs($this->ownerA)->getJson("{$apiA}/consumption")->assertOk()->assertJsonPath('ai.own_usd', 0.2);
    $this->actingAs($this->ownerB)->getJson('/api/platform/ai-usage')->assertForbidden();
});
