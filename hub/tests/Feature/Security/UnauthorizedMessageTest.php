<?php

use App\Domain\Workspaces\Enums\WorkspaceRole;

/*
 * Una pantalla sin permiso dice «No tienes permiso para hacer esto.» y no el texto en inglés de Laravel (0.68.0: se vio
 * al entrar como un Agente desde la plataforma, en el Inicio).
 */

it('el 403 sin motivo propio sale en español', function () {
    $owner = $this->userWith2fa(['name' => 'Laura Dueña']);
    $ws = $this->workspaceFor($owner, 'Pinturas La 14');
    $agent = $this->userWith2fa(['name' => 'Mayerli Agente']);
    $ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);

    $this->actingAs($agent)->getJson("/api/w/{$ws->publicId()}/home")
        ->assertForbidden()
        ->assertJsonPath('message', 'No tienes permiso para hacer esto.');
});
