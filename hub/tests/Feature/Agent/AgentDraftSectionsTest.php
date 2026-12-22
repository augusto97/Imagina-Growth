<?php

declare(strict_types=1);

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;

/*
 * El borrador del agente por partes (0.77.0, inteligencia.md §6.14): guardar una sección no se lleva los cambios sin
 * publicar de otra, y dos pestañas no se pisan.
 */

beforeEach(function () {
    Cache::flush();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    app(CurrentWorkspace::class)->run($this->ws, fn () => AgentSettings::query()->create([
        'workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'persona_name' => 'Sofía',
        'handoff_rules' => ['keywords' => [], 'intents' => [], 'on_sale' => true, 'on_booking' => true, 'notify_sale' => true, 'unreadable_media' => 'ask'],
        'learning' => ['mode' => 'auto', 'memory' => true, 'ask' => true, 'organize' => true],
    ]));
});

/** Lo que la pantalla mandaba hasta la 0.76.0: todo lo que cargó, con lo que se cambió encima. */
function wholeForm(array $settings, array $changes): array
{
    return ['draft' => true] + array_replace_recursive(array_diff_key($settings, array_flip(['updated_at', 'policies', 'scope', 'instructions'])), $changes);
}

it('guardar otra sección no se lleva los cambios sin publicar, como los mandaba la pantalla de antes', function () {
    $this->actingAs($this->owner);
    $loaded = $this->getJson("{$this->api}/agent/settings")->assertOk()->json('settings');
    $this->putJson("{$this->api}/agent/settings", wholeForm($loaded, ['handoff_rules' => ['on_sale' => false, 'on_booking' => false]]))->assertOk();

    // «Cómo aprende», con el formulario que la pantalla volvió a cargar (lo publicado).
    $again = $this->getJson("{$this->api}/agent/settings")->assertOk()->json('settings');
    $this->putJson("{$this->api}/agent/settings", wholeForm($again, ['learning' => ['mode' => 'review']]))->assertOk();

    $changes = $this->getJson("{$this->api}/agent/config")->assertOk()->json('changes');
    expect($changes)->toHaveCount(1)
        ->and($changes[0]['key'])->toBe('handoff_rules')
        ->and($changes[0]['after'])->toMatchArray(['on_sale' => false, 'on_booking' => false]);
    $this->postJson("{$this->api}/agent/config/publish")->assertOk();
    $this->getJson("{$this->api}/agent/settings")->assertJsonPath('settings.handoff_rules.on_sale', false)->assertJsonPath('settings.handoff_rules.on_booking', false)
        ->assertJsonPath('settings.learning.mode', 'review');
});

it('guardar sin tocar nada no deja cambios por publicar', function () {
    $this->actingAs($this->owner);
    $loaded = $this->getJson("{$this->api}/agent/settings?view=draft")->assertOk()->json('settings');
    $this->putJson("{$this->api}/agent/settings", wholeForm($loaded, []))->assertOk()->assertJsonPath('draft.pending', 0);
    expect($this->getJson("{$this->api}/agent/config")->json('changes'))->toBe([]);
});

it('después de guardar y al recargar, la pantalla muestra el borrador; el resumen, lo que atiende hoy', function () {
    $this->actingAs($this->owner);
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'handoff_rules' => ['on_sale' => false], 'attention' => ['when' => 'out_of_hours']])->assertOk()
        ->assertJsonPath('settings.handoff_rules.on_sale', false)->assertJsonPath('draft.pending', 2);

    $this->getJson("{$this->api}/agent/settings?view=draft")->assertJsonPath('settings.handoff_rules.on_sale', false)
        ->assertJsonPath('settings.attention.when', 'out_of_hours')->assertJsonPath('live.attention.when', 'always');
    // Lo que usa el agente en los chats sigue igual hasta publicar.
    $this->getJson("{$this->api}/agent/settings")->assertJsonPath('settings.handoff_rules.on_sale', true)->assertJsonPath('settings.attention.when', 'always');
});

it('dos pestañas que guardan secciones distintas se suman', function () {
    $this->actingAs($this->owner);
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'base' => ['handoff_rules' => ['on_sale' => true, 'on_booking' => true]],
        'handoff_rules' => ['on_sale' => false, 'on_booking' => false]])->assertOk();
    // La otra se abrió antes de ese guardado: manda lo suyo y cómo lo encontró.
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'base' => ['personality' => ['style' => 'warm'], 'handoff_rules' => ['unreadable_media' => 'ask']],
        'personality' => ['style' => 'direct'], 'handoff_rules' => ['unreadable_media' => 'handoff']])->assertOk()->assertJsonPath('draft.pending', 2);

    $this->postJson("{$this->api}/agent/config/publish")->assertOk();
    $settings = $this->getJson("{$this->api}/agent/settings")->json('settings');
    expect($settings['personality']['style'])->toBe('direct')
        ->and($settings['handoff_rules'])->toMatchArray(['on_sale' => false, 'on_booking' => false, 'unreadable_media' => 'handoff'])
        ->and($settings['persona_name'])->toBe('Sofía');
});

it('si alguien cambió lo mismo mientras tanto, pregunta en lugar de pisarlo', function () {
    $this->actingAs($this->owner);
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'base' => ['persona_name' => 'Sofía'], 'persona_name' => 'Laura'])->assertOk();

    $late = ['draft' => true, 'base' => ['persona_name' => 'Sofía', 'max_steps' => 6], 'persona_name' => 'Marta', 'max_steps' => 4];
    $this->putJson("{$this->api}/agent/settings", $late)->assertStatus(409)->assertJsonPath('code', 'draft_conflict')
        ->assertJsonPath('conflicts', ['persona_name'])->assertJsonPath('settings.persona_name', 'Laura');
    // No guardó nada a medias.
    $this->getJson("{$this->api}/agent/settings?view=draft")->assertJsonPath('settings.persona_name', 'Laura')->assertJsonPath('settings.max_steps', 6);

    // Si los dos escribieron lo mismo no hay nada que preguntar, y con «Dejar lo mío» gana lo de la persona.
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'base' => ['persona_name' => 'Sofía'], 'persona_name' => 'Laura'])->assertOk();
    $this->putJson("{$this->api}/agent/settings", $late + ['overwrite' => true])->assertOk()->assertJsonPath('settings.persona_name', 'Marta')->assertJsonPath('settings.max_steps', 4);
});

it('devolver una opción a como estaba la quita de los cambios, y descartar deja lo publicado', function () {
    $this->actingAs($this->owner);
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'base' => ['handoff_rules' => ['on_sale' => true]], 'handoff_rules' => ['on_sale' => false]])->assertJsonPath('draft.pending', 1);
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'base' => ['handoff_rules' => ['on_sale' => false]], 'handoff_rules' => ['on_sale' => true]])
        ->assertOk()->assertJsonPath('draft.pending', 0);

    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'base' => ['max_steps' => 6], 'max_steps' => 4])->assertJsonPath('draft.pending', 1);
    $this->postJson("{$this->api}/agent/config/discard")->assertOk();
    $this->getJson("{$this->api}/agent/settings?view=draft")->assertJsonPath('settings.max_steps', 6)->assertJsonPath('draft.pending', 0);
});

it('el mensaje de espera de fábrica no cuenta como cambio, ni el que ya quedó guardado así', function () {
    $this->actingAs($this->owner);
    $text = $this->getJson("{$this->api}/agent/settings?view=draft")->json('settings.review.hold_text');
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'review' => ['enabled' => true, 'hold_text' => $text]])->assertOk();
    $change = $this->getJson("{$this->api}/agent/config")->json('changes.0');
    expect($change['fields'])->toBe(['enabled']);

    // Un borrador que ya traía el texto de fábrica como si fuera un cambio deja de mostrarlo.
    app(CurrentWorkspace::class)->run($this->ws, fn () => AgentSettings::query()->where('workspace_id', $this->ws->id)->firstOrFail()
        ->forceFill(['draft' => ['settings' => ['review' => ['hold_text' => $text]], 'updated_at' => now()->toIso8601String()]])->save());
    expect($this->getJson("{$this->api}/agent/config")->json('changes'))->toBe([]);
});

it('cómo aprende y encender el agente se aplican al guardar, sin publicar', function () {
    $this->actingAs($this->owner);
    $this->putJson("{$this->api}/agent/settings", ['draft' => true, 'learning' => ['mode' => 'review'], 'enabled' => false])->assertOk()->assertJsonPath('draft.pending', 0);
    $this->getJson("{$this->api}/agent/settings")->assertJsonPath('settings.learning.mode', 'review')->assertJsonPath('settings.enabled', false)
        ->assertJsonPath('settings.learning.memory', true)->assertJsonPath('settings.default_mode', 'auto');
});

it('la ficha se guarda por partes: dos personas en partes distintas se suman y en la misma, pregunta', function () {
    $this->actingAs($this->owner);
    $this->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true, 'scope' => 'ropa', 'profile' => ['about' => 'Tienda de ropa.', 'returns' => 'Cambios en 30 días.']])->assertOk();
    $this->postJson("{$this->api}/agent/config/publish")->assertOk();

    $this->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true, 'base' => ['profile' => ['returns' => 'Cambios en 30 días.']], 'profile' => ['returns' => 'Cambios en 15 días.']])
        ->assertOk()->assertJsonPath('profile.sections.about', 'Tienda de ropa.')->assertJsonPath('profile.scope', 'ropa');
    // La otra persona abrió la ficha antes: cambia otra parte y no se lleva la primera.
    $this->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true, 'base' => ['profile' => ['shipping' => '']], 'profile' => ['shipping' => 'Envíos a todo el país.']])
        ->assertOk()->assertJsonPath('profile.sections.returns', 'Cambios en 15 días.')->assertJsonPath('draft.pending', 2);

    $late = ['draft' => true, 'base' => ['profile' => ['returns' => 'Cambios en 30 días.']], 'profile' => ['returns' => 'Cambios en 60 días.']];
    $this->putJson("{$this->api}/agent/knowledge/profile", $late)->assertStatus(409)->assertJsonPath('conflicts', ['profile.returns'])
        ->assertJsonPath('profile.sections.returns', 'Cambios en 15 días.');
    $this->putJson("{$this->api}/agent/knowledge/profile", $late + ['overwrite' => true])->assertOk()
        ->assertJsonPath('profile.sections.returns', 'Cambios en 60 días.')->assertJsonPath('profile.sections.shipping', 'Envíos a todo el país.');
    // Vaciar una parte también es un cambio.
    $this->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true, 'base' => ['profile' => ['about' => 'Tienda de ropa.']], 'profile' => ['about' => null]])
        ->assertOk()->assertJsonPath('profile.sections.about', '');
});

it('las reglas de a quién va cada chat no se pisan si otra persona las cambió', function () {
    $this->actingAs($this->owner);
    $rule = fn (string $channel) => ['agent' => 'main', 'conditions' => ['channels' => [$channel]]];
    $this->putJson("{$this->api}/agent/routing", ['base' => [], 'rules' => [$rule('whatsapp')]])->assertOk();
    $this->putJson("{$this->api}/agent/routing", ['base' => [], 'rules' => [$rule('instagram')]])->assertStatus(409)
        ->assertJsonPath('conflicts', ['routing'])->assertJsonPath('routing.0.conditions.channels', ['whatsapp']);
    $this->putJson("{$this->api}/agent/routing", ['base' => [$rule('whatsapp')], 'rules' => [$rule('whatsapp'), $rule('instagram')]])->assertOk()->assertJsonCount(2, 'routing');
});

it('dos personas que guardan el mismo procedimiento no se pisan en silencio', function () {
    $this->actingAs($this->owner);
    $body = fn (string $steps, array $extra = []): array => ['name' => 'Cambios y devoluciones', 'trigger' => 'La persona quiere cambiar o devolver', 'steps' => $steps, 'status' => 'active'] + $extra;
    $made = $this->postJson("{$this->api}/agent/procedures", $body('Pide el número del pedido.'))->assertCreated()->json('procedure');
    expect($made['updated_at'])->not->toBeNull();

    $this->travel(1)->minutes();
    $url = "{$this->api}/agent/procedures/{$made['id']}";
    $mine = $this->putJson($url, $body('Pide el pedido y el motivo.', ['seen' => $made['updated_at']]))->assertOk()->json('procedure');

    // La otra persona lo abrió antes de ese guardado.
    $this->putJson($url, $body('Pide la factura.', ['seen' => $made['updated_at']]))->assertStatus(409)
        ->assertJsonPath('code', 'draft_conflict')
        ->assertJsonPath('procedure.steps', 'Pide el pedido y el motivo.')
        ->assertJsonPath('procedure.updated_at', $mine['updated_at']);

    // Si decide dejar lo suyo, va sin `seen`.
    $this->putJson($url, $body('Pide la factura.'))->assertOk()->assertJsonPath('procedure.steps', 'Pide la factura.');
});

it('dos personas que cambian el mismo agente no se pisan en silencio; si cambian cosas distintas, quedan las dos', function () {
    $this->actingAs($this->owner);
    $key = $this->postJson("{$this->api}/agent/agents", ['template' => 'support'])->assertSuccessful()->json('agent.key');
    $url = "{$this->api}/agent/agents/{$key}";
    $agent = $this->getJson($url)->assertOk()->json('agent');

    $this->putJson($url, ['name' => 'Soporte técnico', 'own' => ['persona_name' => 'Mateo'], 'base' => ['name' => $agent['name'], 'own' => ['persona_name' => $agent['own']['persona_name']]]])->assertOk();

    // Otra parte del mismo agente: entra, y lo de antes sigue.
    $this->putJson($url, ['description' => 'Dudas de pedidos', 'base' => ['description' => $agent['description']]])->assertOk()
        ->assertJsonPath('agent.name', 'Soporte técnico')->assertJsonPath('agent.description', 'Dudas de pedidos');

    // Lo mismo que ya cambió la otra persona: se pregunta.
    $this->putJson($url, ['own' => ['persona_name' => 'Laura'], 'base' => ['own' => ['persona_name' => $agent['own']['persona_name']]]])->assertStatus(409)
        ->assertJsonPath('code', 'draft_conflict')->assertJsonPath('agent.own.persona_name', 'Mateo');
    $this->putJson($url, ['own' => ['persona_name' => 'Laura'], 'overwrite' => true])->assertOk()->assertJsonPath('agent.own.persona_name', 'Laura')
        ->assertJsonPath('agent.name', 'Soporte técnico');
});
