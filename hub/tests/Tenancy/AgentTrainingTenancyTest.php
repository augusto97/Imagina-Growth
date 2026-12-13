<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * «Entrenar» (0.38.0, hub/CLAUDE.md §4): cada conversación es de una persona en un espacio de trabajo. Nadie lee, responde,
 * aplica ni descarta la de otro negocio ni la de otra persona del mismo equipo, y quien no atiende la bandeja no entra.
 */

beforeEach(function () {
    FakeAiGateway::install()->enabled = false;
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        app(CurrentWorkspace::class)->run($ws, fn () => AgentSettings::query()->create(['workspace_id' => $ws->id, 'enabled' => true, 'default_mode' => 'auto',
            'max_steps' => 6, 'profile' => ['about' => "Tienda {$k}."], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'api' => "/api/w/{$ws->publicId()}/agent/training"];
    }
    $this->training = $this->actingAs($this->a->owner)->postJson($this->a->api, ['kind' => 'free'])->assertCreated()->json('data.id');
    $this->message = $this->actingAs($this->a->owner)->postJson("{$this->a->api}/{$this->training}/messages", ['text' => 'Saluda siempre por el nombre de la tienda.'])
        ->assertCreated()->json('data.1.id');
});

it('nadie de otro espacio de trabajo lee, responde, aplica ni descarta una conversación', function () {
    // Con su propio espacio de trabajo y los IDs del otro: no existen.
    $this->actingAs($this->b->owner)->getJson($this->b->api)->assertOk()->assertJsonPath('data', null);
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/{$this->training}/messages", ['text' => 'Hola'])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/messages/{$this->message}/apply")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/messages/{$this->message}/dismiss")->assertNotFound();
    // Con el espacio de trabajo del otro: no es miembro, no existe.
    $this->actingAs($this->b->owner)->postJson("{$this->a->api}/{$this->training}/messages", ['text' => 'Hola'])->assertNotFound();

    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => AgentLesson::query()->count()))->toBe(0)
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => AgentTraining::query()->count()))->toBe(0);
});

it('otra persona del mismo equipo no ve ni toca la conversación de alguien más', function () {
    $admin = $this->addMember($this->a->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->getJson($this->a->api)->assertOk()->assertJsonPath('data', null);
    $this->actingAs($admin)->postJson("{$this->a->api}/{$this->training}/messages", ['text' => 'Hola'])->assertNotFound();
    $this->actingAs($admin)->postJson("{$this->a->api}/messages/{$this->message}/apply")->assertNotFound();
    $this->actingAs($admin)->postJson("{$this->a->api}/messages/{$this->message}/dismiss")->assertNotFound();

    // Su propia conversación no cierra la de la otra persona.
    $this->actingAs($admin)->postJson($this->a->api, ['kind' => 'free'])->assertCreated();
    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => AgentTraining::query()->where('status', 'open')->count()))->toBe(2);
});

it('quien no atiende la bandeja no entrena al agente', function () {
    $viewer = $this->addMember($this->a->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($this->a->api)->assertForbidden();
    $this->actingAs($viewer)->postJson($this->a->api, ['kind' => 'free'])->assertForbidden();
});
