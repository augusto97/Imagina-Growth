<?php

/*
 * El interruptor de los informes por correo (0.84.0, hub/CLAUDE.md §4): es de cada persona en cada negocio.
 */

it('apagar el informe en un negocio no lo apaga en el otro, ni lo mueve alguien de afuera', function () {
    $owner = $this->userWith2fa();
    $a = $this->workspaceFor($owner, 'Tienda A');
    $b = $this->workspaceFor($owner, 'Tienda B');
    $stranger = $this->userWith2fa();
    $this->workspaceFor($stranger, 'Otra');
    $url = fn ($ws) => '/api/w/'.$ws->publicId().'/reports';

    $this->actingAs($owner)->putJson($url($a).'/email', ['report' => 'weekly', 'on' => false])->assertOk();
    $this->getJson($url($a))->assertOk()->assertJsonPath('emails.weekly', false)->assertJsonPath('recipients.weekly.count', 0);
    $this->getJson($url($b))->assertOk()->assertJsonPath('emails.weekly', true)->assertJsonPath('recipients.weekly.count', 1);

    $this->actingAs($stranger)->putJson($url($b).'/email', ['report' => 'weekly', 'on' => false])->assertNotFound();
    $this->actingAs($owner)->getJson($url($b))->assertOk()->assertJsonPath('emails.weekly', true);
});
