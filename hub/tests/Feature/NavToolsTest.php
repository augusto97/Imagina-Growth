<?php

use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Support\NavTools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §3): lo que no se usa no aparece. /api/me dice qué herramientas de
 * Estrategias usa cada espacio de trabajo (`in_use`) y cuáles fijó la persona en el menú (`nav_pins`).
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
});

function navWorkspace(object $test, object $user, string $id): array
{
    $ws = collect($test->actingAs($user->fresh())->getJson('/api/me')->assertOk()->json('workspaces'))->firstWhere('id', $id);
    expect($ws)->not->toBeNull();

    return $ws;
}

it('la lista de herramientas es la misma que la de la SPA', function () {
    $fixture = json_decode((string) file_get_contents(base_path('tests/fixtures/nav/tools.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($fixture['tools'])->toBe(NavTools::KEYS)
        ->and(array_merge(...array_values($fixture['groups'])))->toBe(NavTools::KEYS);
});

it('un espacio de trabajo nuevo no usa ninguna herramienta', function () {
    expect(navWorkspace($this, $this->owner, $this->ws->publicId()))
        ->in_use->toBe([])
        ->nav_pins->toBe([]);
});

it('una automatización saca las automatizaciones y lo que sirve a ellas; una archivada no cuenta', function () {
    DB::table('flows')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'name' => 'Viejo', 'status' => 'archived', 'trigger' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    expect(navWorkspace($this, $this->owner, $this->ws->publicId())['in_use'])->toBe([]);

    DB::table('flows')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'name' => 'Carrito abandonado', 'status' => 'active', 'trigger' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    expect(navWorkspace($this, $this->owner, $this->ws->publicId())['in_use'])->toBe(['flows', 'templates', 'copilot']);
});

it('una estrategia activa saca las herramientas de sus bloques', function () {
    $definition = collect(StrategyRegistry::all())->first(fn ($d) => NavTools::forStrategy($d) !== []);
    expect($definition)->not->toBeNull();
    DB::table('workspace_strategies')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'strategy_key' => $definition->key, 'status' => 'paused',
        'activated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(navWorkspace($this, $this->owner, $this->ws->publicId())['in_use'])->toContain(...NavTools::forStrategy($definition));
});

it('las reseñas que se piden solas y los avisos guardados encendidos cuentan; los de fábrica no', function () {
    DB::table('commerce_settings')->insert(['workspace_id' => $this->ws->id, 'recommendations' => json_encode(['enabled' => false]), 'watches' => json_encode(['enabled' => true]), 'created_at' => now(), 'updated_at' => now()]);
    $settings = (array) $this->ws->settings;
    $settings['reviews'] = ['request' => ['enabled' => true]];
    $this->ws->forceFill(['settings' => $settings])->save();

    expect(navWorkspace($this, $this->owner, $this->ws->publicId())['in_use'])->toBe(['watches', 'reviews']);
});

it('no se contagia entre espacios de trabajo', function () {
    $other = $this->workspaceFor($this->owner, 'Otra tienda');
    DB::table('flows')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $other->id, 'name' => 'Bienvenida', 'status' => 'paused', 'trigger' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    expect(navWorkspace($this, $this->owner, $other->publicId())['in_use'])->toBe(['flows', 'templates', 'copilot'])
        ->and(navWorkspace($this, $this->owner, $this->ws->publicId())['in_use'])->toBe([]);
});

it('cada persona fija sus herramientas en el menú, en el orden del menú y sin claves inventadas', function () {
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/nav-pins", ['pins' => ['reviews', 'flows', 'reviews']])
        ->assertOk()->assertJsonPath('pins', ['flows', 'reviews']);
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/nav-pins", ['pins' => ['flows', 'hackeo']])
        ->assertUnprocessable();

    $colleague = $this->userWith2fa();
    $this->ws->users()->attach($colleague->id, ['role' => 'viewer']);
    // Una persona de solo lectura también fija para sí; no cambia lo que ven los demás.
    $this->actingAs($colleague)->putJson("/api/w/{$this->ws->publicId()}/nav-pins", ['pins' => ['loyalty']])->assertOk();

    expect(navWorkspace($this, $this->owner, $this->ws->publicId())['nav_pins'])->toBe(['flows', 'reviews'])
        ->and(navWorkspace($this, $colleague, $this->ws->publicId())['nav_pins'])->toBe(['loyalty'])
        ->and(DB::table('onboarding_user_states')->where('user_id', $colleague->id)->value('welcome_seen_at'))->toBeNull();

    // Fijar nada lo limpia; en otro espacio de trabajo no existe.
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/nav-pins", ['pins' => []])->assertOk()->assertJsonPath('pins', []);
    expect(navWorkspace($this, $this->owner, $this->ws->publicId())['nav_pins'])->toBe([]);
});

it('no se fija en un espacio de trabajo ajeno', function () {
    $stranger = $this->userWith2fa();
    $this->actingAs($stranger)->putJson("/api/w/{$this->ws->publicId()}/nav-pins", ['pins' => ['flows']])->assertNotFound();

    expect(DB::table('onboarding_user_states')->where('user_id', $stranger->id)->exists())->toBeFalse();
});

it('fijar no pisa que la persona ya vio la bienvenida', function () {
    DB::table('onboarding_user_states')->insert(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'welcome_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/nav-pins", ['pins' => ['quotes']])->assertOk();

    $row = DB::table('onboarding_user_states')->where('user_id', $this->owner->id)->first();
    expect($row->welcome_seen_at)->not->toBeNull()
        ->and(json_decode((string) $row->nav_pins, true))->toBe(['quotes']);
});
