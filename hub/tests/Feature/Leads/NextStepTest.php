<?php

require_once __DIR__.'/LeadsHelpers.php';

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadAssistantMark;
use App\Domain\Services\Leads\Models\LeadTask;
use Carbon\CarbonImmutable;

/*
 * El próximo paso y las tareas en la zona del negocio (0.78.0): lo que se anota para el 23 sale el 23, y no la tarde
 * del 22 que es la medianoche de Londres.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    // Martes 22 de diciembre de 2026, 8:00 p. m. en Bogotá: en Londres ya es 23.
    $this->travelTo(CarbonImmutable::parse('2026-12-22 20:00:00', 'America/Bogota'));
    $this->base = "/api/w/{$this->ws->publicId()}/leads";
    $this->reload = fn (Lead $lead) => leadsRun($this, fn () => Lead::query()->findOrFail($lead->id));
});

it('guarda el próximo paso a las 9 a. m. del negocio, sin adelantarlo en «Hoy»', function () {
    $lead = leadsRow($this);
    $this->actingAs($this->owner)->patchJson($this->base.'/'.$lead->publicId(), ['next_step' => 'Llamar', 'next_step_at' => '2026-12-23'])->assertOk();
    expect(($this->reload)($lead)->next_step_at->toIso8601ZuluString())->toBe('2026-12-23T14:00:00Z');
    expect($this->getJson($this->base.'/today')->assertOk()->json('counts.next_step'))->toBe(0);

    // El 23, desde la mañana hasta la noche, toca hoy y no está vencido; el 24 sí.
    foreach (['2026-12-23 08:00:00' => false, '2026-12-23 21:00:00' => false, '2026-12-24 08:00:00' => true] as $at => $overdue) {
        $this->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
        $items = collect($this->getJson($this->base.'/today')->assertOk()->json('items'))->where('kind', 'next_step')->values();
        expect($items)->toHaveCount(1)->and($items[0]['overdue'])->toBe($overdue, $at);
    }

    // Con hora (otra app) se respeta el instante, y se puede quitar.
    $this->patchJson($this->base.'/'.$lead->publicId(), ['next_step_at' => '2026-12-26T15:00:00-05:00'])->assertOk();
    expect(($this->reload)($lead)->next_step_at->toIso8601ZuluString())->toBe('2026-12-26T20:00:00Z');
    $this->patchJson($this->base.'/'.$lead->publicId(), ['next_step_at' => null])->assertOk()->assertJsonPath('next_step_at', null);
});

it('una tarea de hoy no sale vencida por la noche', function () {
    $lead = leadsRow($this);
    leadsRun($this, fn () => LeadTask::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'kind' => 'call',
        'title' => 'Llamar', 'due_at' => CarbonImmutable::parse('2026-12-22 09:00:00', 'America/Bogota')->utc(), 'status' => 'open', 'source' => 'user']));
    $task = collect($this->actingAs($this->owner)->getJson($this->base.'/today')->assertOk()->json('items'))->firstWhere('kind', 'task');
    expect($task['overdue'])->toBeFalse();
});

it('la migración corre los que ya estaban a la mañana de su día, con lo que el vendedor marcó, y se puede deshacer', function () {
    $day = leadsRow($this, ['next_step' => 'Llamar', 'next_step_at' => CarbonImmutable::parse('2026-12-23 00:00:00', 'UTC')]);
    $timed = leadsRow($this, ['next_step' => 'Visita', 'next_step_at' => CarbonImmutable::parse('2026-12-23 20:30:00', 'UTC')]);
    $key = fn (string $at) => 'next:'.$day->publicId().':'.CarbonImmutable::parse($at, 'UTC')->getTimestamp();
    leadsRun($this, fn () => LeadAssistantMark::query()->create(['workspace_id' => $this->ws->id, 'item_key' => $key('2026-12-23 00:00:00'), 'lead_id' => $day->id, 'status' => 'done']));

    $migration = require database_path('migrations/2027_09_28_780601_move_next_steps_to_business_morning.php');
    $at = fn (Lead $lead) => ($this->reload)($lead)->next_step_at->toIso8601ZuluString();
    $mark = fn () => leadsRun($this, fn () => LeadAssistantMark::query()->where('lead_id', $day->id)->value('item_key'));
    foreach ([1, 2] as $ignored) { // dos veces: la segunda no mueve nada
        $migration->up();
        expect($at($day))->toBe('2026-12-23T14:00:00Z')->and($at($timed))->toBe('2026-12-23T20:30:00Z')->and($mark())->toBe($key('2026-12-23 14:00:00'));
    }
    $migration->down();
    expect($at($day))->toBe('2026-12-23T00:00:00Z')->and($mark())->toBe($key('2026-12-23 00:00:00'));
});
