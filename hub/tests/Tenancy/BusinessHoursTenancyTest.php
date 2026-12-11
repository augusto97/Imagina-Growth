<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Un solo horario por día (0.34.0, A11, hub/CLAUDE.md §4): el horario de un espacio de trabajo no se cambia desde otro
 * y lo que lee el agente de uno (fuera de horario, aclaraciones) nunca sale del horario de otro.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'url' => "/api/w/{$ws->publicId()}"];
    }
    $this->week = ['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-18:00',
        'sat' => '09:00-13:00', 'sun' => null, 'closed_holidays' => true];
});

it('no deja cambiar el horario de otro espacio de trabajo', function () {
    $this->actingAs($this->b->owner)->patchJson($this->a->url, ['business_hours' => $this->week])->assertNotFound();
    expect(BusinessHours::of($this->a->ws->fresh()))->toBeNull();

    $this->actingAs($this->a->owner)->patchJson($this->a->url, ['business_hours' => $this->week])->assertOk();
    expect(BusinessHours::of($this->a->ws->fresh()))->toBe($this->week)
        ->and(BusinessHours::of($this->b->ws->fresh()))->toBeNull();
});

it('el agente de cada espacio de trabajo usa solo su horario', function () {
    $this->actingAs($this->a->owner)->patchJson($this->a->url, ['business_hours' => $this->week])->assertOk();
    // Sábado 21 de noviembre de 2026 a las 11:00: A atiende (sábado de 9:00 a 13:00); B, con el de fábrica, no.
    $at = CarbonImmutable::parse('2026-11-21 11:00', 'America/Bogota');
    foreach (['a' => false, 'b' => true] as $k => $out) {
        $ws = $this->{$k}->ws->fresh();
        $result = app(CurrentWorkspace::class)->run($ws, fn () => AgentAttention::outOfHours($ws, AgentSettings::current($ws->id), $at));
        expect($result)->toBe($out);
    }
});
