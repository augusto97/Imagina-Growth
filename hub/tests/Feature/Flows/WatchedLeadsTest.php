<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Leads\Support\Pipelines;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * «Un lead lleva N días en la misma etapa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1). Es el miércoles 18 de noviembre de 2026 a las 10.
 */

beforeEach(function () {
    $this->waitingWorld();
    $this->sales = $this->inside(fn () => tap(Pipelines::default($this->ws->id))->update(['stages' => LeadDefaults::STAGES]));
});

/** @param array<string, mixed> $attrs */
function wldLead($test, string $stage = 'new', array $attrs = [], ?Contact $contact = null): Lead
{
    return $test->inside(fn () => Lead::query()->create($attrs + ['workspace_id' => $test->ws->id, 'pipeline_id' => $test->sales->id, 'contact_id' => ($contact ?? $test->contact)->id,
        'stage' => $stage, 'stage_changed_at' => now(), 'origin' => 'form', 'last_activity_at' => now()]));
}

function wldMove($test, Lead $lead, string $to): void
{
    $test->inside(fn () => app(ChangeLeadStage::class)->handle($test->ws, Lead::query()->findOrFail($lead->id), $to));
}

it('entra el lead que lleva ese tiempo sin moverse, y una sola vez', function () {
    $this->waitingFlow($this->watchOf('lead_in_stage', 3, 'days'));
    $still = wldLead($this);
    $moves = wldLead($this, 'contacted', contact: $this->flowContact('leo@ejemplo.com', '+573001112233'));

    $this->later(2 * 1440);
    expect($this->entered())->toBe([]);

    wldMove($this, $moves, 'qualified'); // el día 2: vuelve a contar
    $this->later(1440 + 20);
    expect($this->entered())->toBe([$still->id])
        ->and($this->runs()[0]->context['props'])->toMatchArray(['lead_id' => $still->publicId(), 'stage' => 'new', 'origin' => 'form', 'pipeline_id' => $this->sales->publicId()]);

    $this->later(1440);
    $this->later(1440);
    expect($this->entered())->toBe([$still->id, $moves->id]);
});

it('no entra el que se ganó o se perdió, ni el de un proveedor', function () {
    $this->waitingFlow($this->watchOf('lead_in_stage', 1, 'days'));
    [$won, $lost, $supplier] = [wldLead($this), wldLead($this, contact: $this->flowContact('leo@ejemplo.com', '+573001112233')), wldLead($this, contact: $this->flowContact('luz@ejemplo.com', '+573004445566'))];
    wldMove($this, $won, 'won');
    wldMove($this, $lost, 'lost');
    $this->inside(fn () => Contact::query()->whereKey($supplier->contact_id)->update(['relationship' => 'supplier']));

    $this->later(1440 + 20);

    expect($this->entered())->toBe([]);
});

it('el que vino en un archivo de otro programa empieza a contar cuando alguien lo mueve aquí', function () {
    $this->waitingFlow($this->watchOf('lead_in_stage', 3, 'days'));
    $brought = wldLead($this);
    $this->inside(fn () => Lead::query()->whereKey($brought->id)->update(['imported_at' => $brought->stage_changed_at])); // como lo deja «Traer mi embudo»

    $this->later(5 * 1440);
    expect($this->entered())->toBe([]);

    wldMove($this, $brought, 'contacted');
    $this->later(3 * 1440 + 20);
    expect($this->entered())->toBe([$brought->id]);
});

it('solo mira las etapas que se eligieron, cada una con su embudo', function () {
    $other = $this->inside(fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Obras', 'is_default' => false,
        'stages' => [['key' => 'proposal', 'label' => 'Visita', 'kind' => 'open'], ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost']]]));
    $flow = $this->waitingFlow($this->watchOf('lead_in_stage', 2, 'hours', ['stages' => [$this->sales->publicId().':proposal']]));
    $mine = wldLead($this, 'proposal');
    wldLead($this, 'new', contact: $this->flowContact('leo@ejemplo.com', '+573001112233'));
    wldLead($this, 'proposal', ['pipeline_id' => $other->id], $this->flowContact('luz@ejemplo.com', '+573004445566'));
    // Uno de antes de que hubiera varios embudos es del principal.
    $old = wldLead($this, 'proposal', ['pipeline_id' => null], $this->flowContact('sol@ejemplo.com', '+573007778899'));

    $this->later(125);

    expect($this->entered())->toEqualCanonicalizing([$mine->id, $old->id])->and($flow->trigger['settings'])->toBe(['stages' => [$this->sales->publicId().':proposal']]);
});

it('termina si alguien lo mueve mientras espera, pero no si lo mueve la propia automatización', function () {
    $this->waitingFlow($this->watchOf('lead_in_stage', 1, 'days'), [
        ['id' => 'st', 'type' => 'lead_stage', 'config' => ['stage' => 'contacted']], $this->waitStep(1, 'days'),
        ['id' => 't', 'type' => 'crm_task', 'config' => ['title' => 'Llamarlo', 'due_days' => 1]],
    ]);
    $lead = wldLead($this);

    $this->later(1440 + 20);
    expect($this->inside(fn () => $lead->refresh()->stage))->toBe('contacted')->and($this->runs()[0]->status)->toBe(FlowRun::WAITING);
    $this->later(1440 + 20);
    expect($this->runs()[0]->status)->toBe(FlowRun::COMPLETED);
    wldMove($this, $lead, 'proposal');

    // Uno al que el equipo movió mientras la automatización esperaba.
    $second = $this->waitingFlow($this->watchOf('lead_in_stage', 2, 'hours'), [$this->waitStep(1, 'days'), $this->messageStep()]);
    $this->later(125);
    $run = collect($this->runs())->firstWhere('flow_id', $second->id);
    expect($run->status)->toBe(FlowRun::WAITING);
    wldMove($this, $lead, 'qualified');
    $this->later(1440);
    $run = $this->inside(fn () => $run->refresh());
    expect([$run->status, $run->exit_reason])->toBe([FlowRun::EXITED, 'not_needed'])->and($this->sent->dispatched)->toBe([]);
});

it('dos leads de la misma persona son dos cosas', function () {
    $this->waitingFlow($this->watchOf('lead_in_stage', 1, 'days'));
    $a = wldLead($this, 'new', ['service' => 'Cocina']);
    $b = wldLead($this, 'new', ['service' => 'Baño']);

    $this->later(1440 + 20);

    expect($this->entered())->toEqualCanonicalizing([$a->id, $b->id]);
});

it('dice cuál etapa ya no existe, y ninguna que haya cerrado la venta', function () {
    $errors = [];
    foreach ([$this->sales->publicId().':no_existe', $this->sales->publicId().':won', 'lpl_01JDZZZZZZZZZZZZZZZZZZZZZZ:new'] as $stage) {
        try {
            $this->inside(fn () => app(SaveFlow::class)->handle(null, ['name' => 'x', 'trigger' => $this->watchOf('lead_in_stage', 1, 'days', ['stages' => [$stage]]), 'graph' => self::chain([self::waitStep()])]));
        } catch (InvalidFlow $e) {
            $errors[] = array_keys($e->errors);
        }
    }

    expect($errors)->toBe([['trigger.settings.stages'], ['trigger.settings.stages'], ['trigger.settings.stages']]);
});

it('si borran la etapa elegida no entra nadie más', function () {
    $this->waitingFlow($this->watchOf('lead_in_stage', 2, 'hours', ['stages' => [$this->sales->publicId().':proposal']]));
    $this->inside(function () {
        Lead::query()->update(['stage' => 'qualified']);
        $this->sales->update(['stages' => array_values(array_filter($this->sales->stages, fn (array $s): bool => $s['key'] !== 'proposal'))]);
    });
    wldLead($this, 'qualified');

    $this->later(125);

    expect($this->entered())->toBe([]);
});

it('se ofrece en los planes que tienen leads', function () {
    $moment = app(WatchedMoments::class)->get('lead_in_stage');

    expect($this->inside(fn () => $moment->available($this->ws)))->toBeTrue()->and($moment->data())->toBe(['lead']);
});
