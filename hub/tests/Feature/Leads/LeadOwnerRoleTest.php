<?php

use App\Domain\Services\Leads\Actions\AssignLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Workspaces\Enums\WorkspaceRole;

require_once __DIR__.'/LeadsHelpers.php';

/*
 * Quién puede quedar a cargo de un lead (0.84.0, modulos.md M18): quien solo mira no lo podría abrir, así que ni se ofrece ni se acepta.
 */
beforeEach(function () {
    leadsSetUp($this);
    $this->viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => leadsContact($this)->id, 'origin' => 'manual', 'stage' => 'new',
        'score' => 10, 'temperature' => 'cold', 'last_activity_at' => now()]));
    $this->api = '/api/w/'.$this->ws->publicId();
});

it('la lista para asignar trae solo a quien puede atender leads', function () {
    $ids = array_column($this->actingAs($this->owner)->getJson($this->api.'/leads/team')->assertOk()->json('data'), 'id');
    expect($ids)->toContain($this->owner->publicId(), $this->seller->publicId())->not->toContain($this->viewer->publicId());
});

it('no deja a cargo a quien solo mira, ni uno por uno, ni a varios, ni una tarea, ni en los turnos', function () {
    $why = 'solo puede ver, así que no podría abrir el lead';
    $this->actingAs($this->owner)->patchJson("{$this->api}/leads/{$this->lead->publicId()}", ['owner_id' => $this->viewer->publicId()])->assertUnprocessable()->assertJsonValidationErrors(['owner_id' => $why]);
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/bulk", ['ids' => [$this->lead->publicId()], 'owner_id' => $this->viewer->publicId()])->assertUnprocessable()->assertJsonValidationErrors(['owner_id' => $why]);
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$this->lead->publicId()}/tasks", ['title' => 'Llamar', 'due_at' => now()->addDay()->toIso8601String(), 'owner_id' => $this->viewer->publicId()])
        ->assertUnprocessable()->assertJsonValidationErrors(['owner_id' => $why]);
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/sellers", ['user_id' => $this->viewer->publicId()])->assertUnprocessable()->assertJsonValidationErrors(['user_id' => $why]);
    expect($this->lead->refresh()->owner_id)->toBeNull();

    $this->actingAs($this->owner)->patchJson("{$this->api}/leads/{$this->lead->publicId()}", ['owner_id' => $this->seller->publicId()])->assertOk();
    $this->actingAs($this->seller)->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk();
});

it('quien pasó a solo mirar deja de recibir leads por turnos', function () {
    leadsRun($this, function () {
        foreach ([$this->viewer, $this->seller] as $user) {
            LeadSeller::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $user->id, 'active' => true]);
        }
        foreach ([1, 2] as $turn) {
            expect(app(AssignLead::class)->handle($this->lead, LeadSettings::for($this->ws->id)))->toBe($this->seller->id);
        }
    });
});
