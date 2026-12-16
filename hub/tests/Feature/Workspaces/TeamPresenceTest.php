<?php

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Equipo (0.61.0): cada persona trae si está atendiendo la bandeja ahora (`online`) y los nombres de sus equipos de la
 * bandeja (`teams`), solo de este espacio de trabajo.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}/members";
});

it('dice quién atiende ahora y en qué equipos está cada persona', function () {
    $sofia = $this->addMember($this->ws, WorkspaceRole::Agent);
    $mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    app(CurrentWorkspace::class)->run($this->ws, function () use ($sofia, $mateo) {
        InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$sofia->id, $mateo->id], 'method' => 'round_robin']);
        InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Soporte', 'member_ids' => [$sofia->id], 'method' => 'least_busy']);
    });
    app(InboxPresence::class)->heartbeat($this->ws->id, $sofia->id, true);

    $members = collect($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('members'))->keyBy('id');
    expect($members[$sofia->publicId()]['online'])->toBeTrue()
        ->and($members[$sofia->publicId()]['teams'])->toBe(['Soporte', 'Ventas'])
        ->and($members[$mateo->publicId()]['online'])->toBeFalse()
        ->and($members[$mateo->publicId()]['teams'])->toBe(['Ventas'])
        ->and($members[$this->owner->publicId()]['teams'])->toBe([]);
});

it('no mezcla los equipos de otro espacio de trabajo', function () {
    $other = $this->workspaceFor($this->userWith2fa());
    $sofia = $this->addMember($this->ws, WorkspaceRole::Agent);
    app(CurrentWorkspace::class)->run($other, fn () => InboxTeam::query()->create(['workspace_id' => $other->id, 'name' => 'Ajeno', 'member_ids' => [$sofia->id], 'method' => 'round_robin']));

    $members = collect($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('members'))->keyBy('id');
    expect($members[$sofia->publicId()]['teams'])->toBe([]);
});
