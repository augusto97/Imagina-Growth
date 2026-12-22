<?php

use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Ids\PrefixedId;

require_once __DIR__.'/LeadsHelpers.php';

/*
 * Más de un embudo (0.78.0, modulos.md M18): se elige al crear el lead, se cambia desde su ficha y cada uno puede recibir
 * solo los leads de un servicio o de un origen. Con uno solo todo sigue igual.
 */

beforeEach(function () {
    leadsSetUp($this);
    $this->base = "/api/w/{$this->ws->publicId()}/leads";
    $this->stages = [
        ['key' => 'new', 'label' => 'Nuevo', 'kind' => 'open'], ['key' => 'contacted', 'label' => 'Contactado', 'kind' => 'open'],
        ['key' => 'demo', 'label' => 'Demo', 'kind' => 'open'], ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost'],
    ];
    $this->funnel = fn (array $data = []): string => $this->actingAs($this->owner)
        ->postJson($this->base.'/pipelines', $data + ['name' => 'Empresas', 'stages' => $this->stages])->assertCreated()->json('id');
    $this->capture = fn (string $email, string $origin, ?string $service = null): Lead => leadsRun($this, fn () => Lead::query()->findOrFail(
        app(LeadIntake::class)->capture(new LeadIntakeInput($this->ws->id, leadsContact($this, ['email' => $email])->id, $origin, $email, $service)),
    ));
});

it('cada embudo recibe los leads nuevos de su servicio o de su origen; el resto va al principal', function () {
    $main = leadsRun($this, fn () => Pipelines::default($this->ws->id));
    $id = ($this->funnel)(['intake' => ['services' => [' Empresarial '], 'origins' => ['meta_lead_ads']]]);
    $this->actingAs($this->owner)->getJson($this->base.'/settings')->assertOk()
        ->assertJsonPath('pipelines.1.intake', ['services' => ['Empresarial'], 'origins' => ['meta_lead_ads']])
        ->assertJsonPath('pipelines.0.intake', ['services' => [], 'origins' => []]);

    $byService = ($this->capture)('a@x.co', 'form', 'Asesoría empresarial');
    $byOrigin = ($this->capture)('b@x.co', 'meta_lead_ads');
    $other = ($this->capture)('c@x.co', 'form', 'Asesoría laboral');
    expect($byService->pipeline_id)->toBe(PrefixedId::decode(LeadPipeline::ID_PREFIX, $id))->and($byService->stage)->toBe('new')
        ->and($byOrigin->pipeline_id)->toBe($byService->pipeline_id)
        ->and($other->pipeline_id)->toBe($main->id);

    // Un origen que no existe no se guarda, y editar las etapas sin tocar la regla la deja igual.
    $this->actingAs($this->owner)->putJson("{$this->base}/pipelines/{$id}", ['name' => 'B2B', 'stages' => $this->stages, 'intake' => ['origins' => ['fax']]])->assertUnprocessable();
    $this->actingAs($this->owner)->putJson("{$this->base}/pipelines/{$id}", ['name' => 'B2B', 'stages' => $this->stages])->assertOk()->assertJsonPath('intake.origins', ['meta_lead_ads']);
});

it('al crear un lead a mano se elige el embudo y la etapa; si ya tenía uno abierto, se actualiza ese y se avisa', function () {
    $id = ($this->funnel)();
    $contact = leadsContact($this);
    $this->actingAs($this->owner)->postJson($this->base, ['contact_id' => $contact->publicId(), 'pipeline' => $id, 'stage' => 'demo'])
        ->assertCreated()->assertJsonPath('pipeline_id', $id)->assertJsonPath('stage', 'demo')->assertJsonPath('already_open', false);
    $this->actingAs($this->owner)->getJson("{$this->base}/board?pipeline={$id}")->assertOk()->assertJsonPath('columns.2.count', 1);

    $main = leadsRun($this, fn () => Pipelines::default($this->ws->id)->publicId());
    $this->actingAs($this->owner)->postJson($this->base, ['contact_id' => $contact->publicId(), 'pipeline' => $main])
        ->assertCreated()->assertJsonPath('already_open', true)->assertJsonPath('pipeline_id', $id);
    $this->actingAs($this->owner)->postJson($this->base, ['contact_id' => $contact->publicId(), 'pipeline' => 'lpl_01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertUnprocessable();
});

it('un lead abierto pasa a otro embudo con su etapa de llegada, y sus indicadores cuentan desde ahí', function () {
    $lead = ($this->capture)('a@x.co', 'form');
    $url = $this->base.'/'.$lead->publicId().'/stage';
    $this->actingAs($this->owner)->postJson($url, ['stage' => 'contacted'])->assertOk();
    $id = ($this->funnel)();

    // Misma clave de etapa en los dos embudos: igual pasa. Y no cuenta como la primera etapa a la que llegó.
    $this->actingAs($this->owner)->postJson($url, ['stage' => 'new', 'pipeline' => $id])->assertOk()
        ->assertJsonPath('pipeline_id', $id)->assertJsonPath('stage', 'new')
        ->assertJsonPath('activities.0.data.funnel.to', 'Empresas');
    $funnel = collect($this->actingAs($this->owner)->getJson("{$this->base}/kpis?days=30&pipeline={$id}")->assertOk()->json('funnel'))->pluck('leads', 'stage');
    expect($funnel['new'])->toBe(1)->and($funnel['contacted'])->toBe(0);
    $this->actingAs($this->owner)->getJson($this->base.'/kpis?days=30')->assertOk()->assertJsonPath('leads', 0);
    // Resultados suma los de todos los embudos.
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results?days=30")->assertOk()->assertJsonPath('leads.total', 1);

    // A una etapa cerrada del otro embudo no; y uno ya ganado tampoco cambia de embudo.
    $main = leadsRun($this, fn () => Pipelines::default($this->ws->id)->publicId());
    $this->actingAs($this->owner)->postJson($url, ['stage' => 'won', 'pipeline' => $main])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson($url, ['stage' => 'won'])->assertOk();
    $this->actingAs($this->owner)->postJson($url, ['stage' => 'new', 'pipeline' => $main])->assertUnprocessable();
});
