<?php

use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Intelligence\Ai\Agent\Models\AgentMoment;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Moments\AgentMoments;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Feature\Inbox\Support\IncidentFixtures;

uses(IncidentFixtures::class);

/*
 * «Muchos escriben por lo mismo» y el aviso del momento (0.93.0, hub/CLAUDE.md §4): lo que pasa en un negocio no se cuenta, no se ve, no se
 * contesta ni se le dice al agente de otro.
 */
beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $this->setUpSays();
        $this->aiNames('el cupón NAVIDAD no funciona');
        $this->{$k.'Chats'} = $this->peopleSay($k === 'a' ? 8 : 10, self::COUPON);
        $this->review();
        $this->{$k} = ['owner' => $this->owner, 'ws' => $this->ws, 'api' => $this->api, 'incident' => $this->incidents()[0]];
    }
});

it('cada negocio cuenta a los suyos y ve lo suyo', function () {
    foreach (['a' => 8, 'b' => 10] as $k => $people) {
        $data = $this->actingAs($this->{$k}['owner'])->getJson("{$this->{$k}['api']}/inbox/incidents")->assertOk()->json('data');
        expect($data)->toHaveCount(1)->and($data[0]['id'])->toBe($this->{$k}['incident']->publicId())->and($data[0]['people'])->toBe($people)->and($data[0]['chats'])->toBe($people);
    }
    // El problema de otro no abre sus chats, ni los propios.
    expect($this->actingAs($this->a['owner'])->getJson("{$this->a['api']}/inbox/conversations?status=all&incident=".$this->b['incident']->publicId())->assertOk()->json('data'))->toBe([]);
});

it('no se ve, no se calla, no se responde ni se le cuenta al agente desde otro negocio', function () {
    $theirs = $this->b['incident']->publicId();
    $a = $this->actingAs($this->a['owner']);
    $a->getJson("{$this->a['api']}/inbox/incidents/{$theirs}")->assertNotFound();
    $a->postJson("{$this->a['api']}/inbox/incidents/{$theirs}/known")->assertNotFound();
    $a->getJson("{$this->b['api']}/inbox/incidents")->assertNotFound();
    $a->putJson("{$this->b['api']}/inbox/incidents", ['enabled' => false])->assertNotFound();
    $a->postJson("{$this->a['api']}/agent/moments", ['text' => 'Ya lo arreglamos', 'until' => 'today', 'incident' => $theirs])->assertNotFound();
    expect(ChatIncident::withoutWorkspaceScope()->findOrFail($this->b['incident']->id)->known_by)->toBeNull()->and(AgentMoment::withoutWorkspaceScope()->count())->toBe(0);
});

it('un aviso del momento es de un solo negocio', function () {
    $id = $this->actingAs($this->b['owner'])->postJson("{$this->b['api']}/agent/moments", ['text' => 'Hoy cerramos a las 3', 'until' => 'today'])->assertCreated()->json('data.0.id');
    $a = $this->actingAs($this->a['owner']);
    expect($a->getJson("{$this->a['api']}/agent/moments")->assertOk()->json('data'))->toBe([])
        ->and(app(CurrentWorkspace::class)->run($this->a['ws'], fn () => AgentMoments::forReply($this->a['ws'])))->toBe([])
        ->and(app(CurrentWorkspace::class)->run($this->b['ws'], fn () => AgentMoments::forReply($this->b['ws'])))->toHaveCount(1);
    $a->patchJson("{$this->a['api']}/agent/moments/{$id}", ['text' => 'Hoy no abrimos'])->assertNotFound();
    $a->deleteJson("{$this->a['api']}/agent/moments/{$id}")->assertNotFound();
    $a->getJson("{$this->b['api']}/agent/moments")->assertNotFound();
    expect(AgentMoment::withoutWorkspaceScope()->firstOrFail()->only(['text', 'removed_at']))->toBe(['text' => 'Hoy cerramos a las 3', 'removed_at' => null]);
});

it('quien solo atiende puede contarle al agente un problema por el que escriben, y nada más', function () {
    app(CurrentWorkspace::class)->run($this->a['ws'], fn () => AgentSettings::query()->create(['workspace_id' => $this->a['ws']->id, 'enabled' => true, 'default_mode' => 'auto']));
    $laura = $this->addMember($this->a['ws'], WorkspaceRole::Agent);
    $this->actingAs($laura)->postJson("{$this->a['api']}/agent/moments", ['text' => 'Hoy no abrimos', 'until' => 'today'])->assertForbidden();
    $made = $this->actingAs($laura)->postJson("{$this->a['api']}/agent/moments", ['text' => 'Ya sabemos del cupón: en una hora queda', 'until' => 'in_1h', 'incident' => $this->a['incident']->publicId()])->assertCreated();
    expect($made->json('data.0'))->toMatchArray(['can_change' => true, 'incident' => ['id' => $this->a['incident']->publicId(), 'name' => 'el cupón NAVIDAD no funciona']]);
    $this->actingAs($this->a['owner'])->getJson("{$this->a['api']}/inbox/incidents")->assertJsonPath('data.0.moment.text', 'Ya sabemos del cupón: en una hora queda');
    $this->actingAs($laura)->deleteJson("{$this->a['api']}/agent/moments/".$made->json('data.0.id'))->assertOk()->assertJsonPath('data', []);
});
