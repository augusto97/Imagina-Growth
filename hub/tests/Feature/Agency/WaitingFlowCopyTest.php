<?php

use App\Domain\Flows\Actions\DuplicateFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Una automatización «Cuando algo no pasa» que se copia (0.93.0): lleva el momento con lo que vale en cualquier negocio. Lo que es del negocio de
 * origen (sus canales, sus equipos, sus etapas) se quita, y como una lista vacía significa «todos», se dice al copiarla y antes de prenderla.
 */

beforeEach(function () {
    $this->w = AgencyWorld::make($this);
    $this->in = fn ($ws, Closure $fn) => app(CurrentWorkspace::class)->run($ws, $fn);
    $this->things = function ($ws): array {
        return ($this->in)($ws, function () use ($ws): array {
            $pipeline = tap(Pipelines::default($ws->id))->update(['stages' => LeadDefaults::STAGES]);

            return ['channel' => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => 'Instagram', 'status' => 'active'])->publicId(),
                'team' => InboxTeam::query()->create(['workspace_id' => $ws->id, 'name' => 'Ventas', 'member_ids' => []])->publicId(), 'stage' => $pipeline->publicId().':new'];
        });
    };
    [$this->a, $this->b] = [($this->things)($this->w->a), ($this->things)($this->w->b)];
    /** Copia esa automatización del negocio A al B, como una plantilla de la agencia. Devuelve la copia y lo que se avisó. */
    $this->copy = function (array $trigger, array $nodes = []): array {
        $w = $this->w;
        $nodes = [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...($nodes ?: [['id' => 'n', 'type' => 'chat_note', 'config' => ['text' => 'Revisar']]])];
        $flow = ($this->in)($w->a, fn () => app(SaveFlow::class)->handle(null, ['name' => 'Nadie contesta', 'trigger' => $trigger, 'graph' => ['nodes' => $nodes, 'edges' => [['from' => 'trigger', 'to' => $nodes[1]['id']]]]],
            $w->clientOwnerA->id)['flow']);
        $id = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/templates'), ['source_workspace' => $w->a->publicId(), 'kind' => 'flow', 'id' => $flow->publicId()])->assertCreated()->json('template.id');
        $res = $this->actingAs($w->member)->postJson($w->api($w->a, "agency/templates/{$id}/apply"), ['workspaces' => [$w->b->publicId()]])->assertOk();

        return [($this->in)($w->b, fn () => Flow::query()->firstOrFail()), implode(' ', $res->json('results.0.warnings'))];
    };
});

it('el chat sin responder de Instagram para Ventas llega mirando todo, y lo dice al copiar y antes de prender', function () {
    [$copy, $warnings] = ($this->copy)(
        ['type' => 'watch', 'moment' => 'chat_unanswered', 'for' => ['value' => 45, 'unit' => 'minutes'], 'business_hours' => true, 'settings' => ['channels' => [$this->a['channel']], 'teams' => [$this->a['team']]]],
        [['id' => 'to', 'type' => 'assign_agent', 'config' => ['mode' => 'team', 'team_id' => $this->a['team']]]],
    );

    expect($copy->status)->toBe('draft')->and($copy->trigger)->toEqual(['type' => 'watch', 'moment' => 'chat_unanswered', 'for' => ['value' => 45, 'unit' => 'minutes'], 'business_hours' => true,
        'settings' => ['channels' => [], 'teams' => []], 'dropped' => ['channels', 'teams']])
        ->and($warnings)->toContain('los canales que miraba, los equipos que miraba')->toContain('aquí mira todo')->toContain('elige quién recibe el chat')->not->toContain('trigger.settings')->not->toContain('graph.')
        ->and(($this->in)($this->w->b, fn () => $copy->draftVersion()->graph['nodes'][1]['config']))->toBe(['mode' => 'team']);

    // Quien la prende ve que mira todo, aunque nadie esté esperando.
    $path = 'flows/'.$copy->publicId();
    $this->actingAs($this->w->clientOwnerB);
    $this->getJson($this->w->api($this->w->b, $path.'/entry'))->assertOk()->assertJsonPath('watch', ['already' => 0, 'dropped' => ['channels', 'teams']]);

    // Al elegir sus canales, ya solo falta lo del equipo; al guardarla sin eso, quedó como la quiere.
    $trigger = ['settings' => ['channels' => [$this->b['channel']], 'teams' => []]] + $copy->trigger;
    $this->patchJson($this->w->api($this->w->b, $path), ['trigger' => $trigger])->assertOk()->assertJsonPath('trigger.dropped', ['teams']);
    $this->patchJson($this->w->api($this->w->b, $path), ['trigger' => array_diff_key($trigger, ['dropped' => 1])])->assertOk()->assertJsonMissingPath('trigger.dropped');
    $this->getJson($this->w->api($this->w->b, $path.'/entry'))->assertOk()->assertJsonPath('watch', null);
});

it('las etapas del embudo tampoco viajan; el tiempo y los tipos de caso, sí', function () {
    [$copy, $warnings] = ($this->copy)(['type' => 'watch', 'moment' => 'lead_in_stage', 'for' => ['value' => 4, 'unit' => 'days'], 'settings' => ['stages' => [$this->a['stage']]]]);

    expect($copy->trigger)->toMatchArray(['moment' => 'lead_in_stage', 'for' => ['value' => 4, 'unit' => 'days'], 'settings' => ['stages' => []], 'dropped' => ['stages']])
        ->and($warnings)->toContain('las etapas que miraba');
});

it('si la prende así, ya lo vio: no se lo sigue diciendo', function () {
    [$copy] = ($this->copy)(['type' => 'watch', 'moment' => 'lead_in_stage', 'for' => ['value' => 4, 'unit' => 'days'], 'business_hours' => false, 'settings' => ['stages' => [$this->a['stage']]]]);
    expect($copy->trigger['dropped'])->toBe(['stages']);

    $this->actingAs($this->w->clientOwnerB);
    $this->postJson($this->w->api($this->w->b, 'flows/'.$copy->publicId().'/publish'), ['activate' => true])->assertOk()->assertJsonPath('status', 'active')->assertJsonMissingPath('trigger.dropped');
    expect($copy->refresh()->trigger)->toMatchArray(['settings' => ['stages' => []]])->not->toHaveKey('dropped');
});

it('lo que no tiene nada de ese negocio llega igual y sin avisos de eso', function () {
    [$copy, $warnings] = ($this->copy)(['type' => 'watch', 'moment' => 'case_due_soon', 'for' => ['value' => 2, 'unit' => 'days'], 'settings' => ['kinds' => ['claim']]]);

    expect($copy->trigger)->toEqual(['type' => 'watch', 'moment' => 'case_due_soon', 'for' => ['value' => 2, 'unit' => 'days'], 'business_hours' => false, 'settings' => ['kinds' => ['claim']]])
        ->and($warnings)->not->toContain('Cuándo empieza');
});

it('duplicar en el mismo negocio lleva todo como está', function () {
    $w = $this->w;
    $copy = ($this->in)($w->a, function () use ($w): Flow {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Nadie contesta', 'trigger' => ['type' => 'watch', 'moment' => 'chat_unanswered', 'for' => ['value' => 30, 'unit' => 'minutes'],
            'settings' => ['channels' => [$this->a['channel']], 'teams' => []]]], $w->clientOwnerA->id)['flow'];

        return app(DuplicateFlow::class)->handle($flow, $w->clientOwnerA->id)->refresh();
    });

    expect($copy->status)->toBe('draft')->and($copy->trigger['settings'])->toBe(['channels' => [$this->a['channel']], 'teams' => []])->and($copy->trigger)->not->toHaveKey('dropped')
        ->and($copy->reentry_policy)->toBe(['mode' => 'always']);
});
