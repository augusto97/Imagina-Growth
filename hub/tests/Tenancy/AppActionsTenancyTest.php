<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
 * Las acciones de la lista (0.90.0) son de cada negocio: la clave guardada en uno no se puede usar, probar ni cambiar desde otro, y las maneja
 * quien administra.
 */

beforeEach(function () {
    $this->calls = [];
    Http::fake(function (HttpRequest $request) {
        $this->calls[] = $request;

        return Http::response([['id' => 'b1', 'name' => 'Pedidos']]);
    });
    $this->draft = ['template' => 'trello', 'name' => 'Crear una tarea', 'when' => 'Cuando quede algo por hacer.', 'inputs' => ['clave' => 'clave-uno', 'token' => 'token-dos', 'tablero' => 'b1', 'lista' => 'l1']];
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $api = "/api/w/{$ws->publicId()}/agent";
        $id = $this->actingAs($owner)->postJson("{$api}/app-actions", ['inputs' => ['clave' => "clave-de-{$k}", 'token' => "token-de-{$k}"] + $this->draft['inputs']] + $this->draft)->assertCreated()->json('action.id');
        $this->{$k} = (object) compact('ws', 'owner', 'api', 'id');
    }
    $this->own = ['inputs' => ['tablero' => 'b1', 'lista' => 'l1']] + $this->draft;   // sin las claves: usa las guardadas
});

it('la clave guardada en otro negocio no se usa ni se cambia, ni por su id ni entrando al otro', function () {
    $this->actingAs($this->a->owner);
    $this->postJson("{$this->a->api}/app-actions/options", ['template' => 'trello', 'input' => 'tablero', 'action' => $this->b->id])->assertNotFound();
    $this->postJson("{$this->a->api}/app-actions/test", $this->own + ['action' => $this->b->id, 'values' => ['tarea' => 'Cotizar']])->assertNotFound();
    $this->putJson("{$this->a->api}/app-actions/{$this->b->id}", $this->own)->assertNotFound();
    foreach ([['get', 'action-gallery'], ['post', 'app-actions/options'], ['post', 'app-actions/test'], ['post', 'app-actions'], ['put', "app-actions/{$this->b->id}"]] as [$verb, $path]) {
        $this->json($verb, "{$this->b->api}/{$path}", $verb === 'get' ? [] : $this->draft)->assertNotFound();
    }
    expect($this->calls)->toBe([]);

    // En el suyo sí, con la suya.
    $this->postJson("{$this->a->api}/app-actions/options", ['template' => 'trello', 'input' => 'tablero', 'action' => $this->a->id])->assertOk();
    expect($this->calls[0]->header('Authorization')[0])->toBe('OAuth oauth_consumer_key="clave-de-a", oauth_token="token-de-a"');
});

it('lo que se probó en un negocio no vale en otro', function () {
    $this->actingAs($this->a->owner)->postJson("{$this->a->api}/app-actions/test", $this->draft + ['values' => ['tarea' => 'Cotizar']])->assertOk()->assertJsonPath('ok', true);
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/app-actions", $this->draft + ['activate' => true])->assertStatus(422)->assertJsonValidationErrors('tested');
    expect(app(CurrentWorkspace::class)->run($this->b->ws, fn () => AgentAction::query()->count()))->toBe(1);
});

it('las maneja quien administra el negocio, no cualquiera del equipo', function () {
    $this->actingAs($this->addMember($this->a->ws, WorkspaceRole::Agent));
    foreach ([['get', 'action-gallery'], ['post', 'app-actions/options'], ['post', 'app-actions/test'], ['post', 'app-actions'], ['put', "app-actions/{$this->a->id}"]] as [$verb, $path]) {
        $this->json($verb, "{$this->a->api}/{$path}", $verb === 'get' ? [] : $this->draft)->assertForbidden();
    }
    expect($this->calls)->toBe([]);
});
