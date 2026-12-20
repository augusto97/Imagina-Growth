<?php

use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * Claves de IA propias (0.70.0) entre espacios de trabajo: la clave de A no se ve, no se comprueba ni se borra desde
 * B, la ruta de B nunca usa la clave de A y lo que A elige por función no cambia lo que usa B.
 */

beforeEach(function () {
    Cache::flush();
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => AiAccess::OWN]);
    app()->forgetInstance(AiGateway::class);

    $this->ownerA = $this->userWith2fa();
    $this->wsA = $this->workspaceFor($this->ownerA, 'Tienda A');
    $this->ownerB = $this->userWith2fa();
    $this->wsB = $this->workspaceFor($this->ownerB, 'Tienda B');

    $this->keyA = app(CurrentWorkspace::class)->run($this->wsA, fn () => AiProviderKey::query()->create([
        'workspace_id' => $this->wsA->id, 'provider' => 'openai', 'secret' => 'sk-proj-solo-de-a-9999', 'hint' => '9999',
        'models' => ['gpt-5.5'], 'status' => 'active', 'checked_at' => now(),
    ]));
    $settings = $this->wsA->settings ?? [];
    data_set($settings, 'ai.models', ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high'], 'fast' => null, 'features' => []]);
    $this->wsA->forceFill(['settings' => $settings])->save();
    AiRouter::forget($this->wsA->id);
    AiRouter::forget($this->wsB->id);
});

test('B no ve la clave de A ni la puede comprobar ni borrar', function () {
    Http::fake(['*' => Http::response(['data' => [['id' => 'gpt-5.5']]])]);
    $apiB = "/api/w/{$this->wsB->publicId()}";

    $this->actingAs($this->ownerB)->getJson("{$apiB}/ai/settings")->assertOk()
        ->assertJsonPath('providers.1.key', 'openai')
        ->assertJsonPath('providers.1.connected', false)
        ->assertJsonPath('providers.1.hint', null)
        ->assertDontSee('9999');

    $this->actingAs($this->ownerB)->postJson("{$apiB}/ai/keys/openai/check")->assertNotFound();
    $this->actingAs($this->ownerB)->deleteJson("{$apiB}/ai/keys/openai")->assertNotFound();
    Http::assertNothingSent();

    expect(AiProviderKey::withoutWorkspaceScope()->whereKey($this->keyA->id)->exists())->toBeTrue();
    // Y A sí la ve.
    $this->actingAs($this->ownerA)->getJson("/api/w/{$this->wsA->publicId()}/ai/settings")->assertOk()
        ->assertJsonPath('providers.1.connected', true)
        ->assertJsonPath('providers.1.hint', '9999');
});

test('B no puede usar la clave de A en sus funciones ni con un modelo que solo A tiene', function () {
    $router = app(AiRouter::class);

    $routeA = $router->route($this->wsA->id);
    expect($routeA?->own)->toBeTrue()
        ->and($routeA?->provider)->toBe('openai')
        ->and($routeA?->key)->toBe('sk-proj-solo-de-a-9999');

    // B no tiene clave y la plataforma no paga: no hay ruta, y nunca la de A.
    expect($router->route($this->wsB->id))->toBeNull()
        ->and($router->missing($this->wsB->id))->toBe('own_key');

    // Elegir el proveedor de A en B se rechaza: B no tiene esa clave.
    $this->actingAs($this->ownerB)->putJson("/api/w/{$this->wsB->publicId()}/ai/models", [
        'main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high'],
    ])->assertUnprocessable();
    AiRouter::forget($this->wsB->id);
    expect($router->route($this->wsB->id))->toBeNull();
});

test('conectar en B no pisa la clave de A', function () {
    Http::fake(['api.openai.com/*' => Http::response(['data' => [['id' => 'gpt-5.5'], ['id' => 'gpt-5.5-mini']]])]);

    $this->actingAs($this->ownerB)->postJson("/api/w/{$this->wsB->publicId()}/ai/keys", [
        'provider' => 'openai', 'key' => 'sk-proj-de-b-1111',
    ])->assertCreated()->assertJsonPath('providers.1.hint', '1111');

    AiRouter::forget($this->wsA->id);
    AiRouter::forget($this->wsB->id);
    expect(AiProviderKey::withoutWorkspaceScope()->whereKey($this->keyA->id)->first()?->secret)->toBe('sk-proj-solo-de-a-9999')
        ->and(AiProviderKey::withoutWorkspaceScope()->where('provider', 'openai')->count())->toBe(2)
        ->and(app(AiRouter::class)->route($this->wsA->id)?->key)->toBe('sk-proj-solo-de-a-9999');
});
