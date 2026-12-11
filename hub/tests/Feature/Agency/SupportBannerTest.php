<?php

use Tests\Feature\Agency\AgencyWorld;

/*
 * Franja «Estás como soporte en X · Volver» (0.34.0, revisión de módulos A14, modulos.md M22): `/api/me` dice en qué
 * negocios entra la persona por la agencia sin ser de su equipo.
 */

beforeEach(function () {
    $this->w = AgencyWorld::make($this);
});

it('marca como soporte los clientes a los que se entra por la agencia', function () {
    $w = $this->w;
    $me = $this->actingAs($w->member->fresh() ?? $w->member)->getJson('/api/me')->assertOk();
    $support = collect($me->json('workspaces'))->pluck('support', 'id');

    expect($support[$w->a->publicId()])->toBeTrue()
        ->and($support[$w->b->publicId()])->toBeTrue()
        ->and($support->has($w->c->publicId()))->toBeFalse();
});

it('el equipo del negocio no está como soporte', function () {
    $w = $this->w;
    $me = $this->actingAs($w->clientOwnerA->fresh() ?? $w->clientOwnerA)->getJson('/api/me')->assertOk();

    expect(collect($me->json('workspaces'))->firstWhere('id', $w->a->publicId())['support'])->toBeFalse();
});
