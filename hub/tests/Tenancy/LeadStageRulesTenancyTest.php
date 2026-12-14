<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Conversions\Platforms\MetaCapiTarget;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Services\Leads\Jobs\SendQualifiedLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * El agente por etapa del embudo (0.46.0, hub/CLAUDE.md §4): las reglas de las etapas, «Escribirles uno por uno» desde
 * una columna, la automatización al entrar a una etapa y el aviso de lead calificado no cruzan espacios de trabajo.
 */

beforeEach(function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Asesorías {$k}");
        [$pipeline, $lead] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $pipeline = Pipelines::default($ws->id);
            $pipeline->forceFill(['stage_rules' => StageRules::normalize(['stages' => ['contacted' => ['goal' => "Lo de {$k}"]]], $pipeline->stages)])->save();
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Ana {$k}", 'email' => "ana{$k}@x.co", 'country' => 'CO']);
            $lead = Lead::query()->create(['workspace_id' => $ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => $contact->id, 'stage' => 'contacted',
                'origin' => 'form', 'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'paid_meta', 'fbclid' => "IwAR-{$k}"],
                'last_activity_at' => now()]);

            return [$pipeline, $lead];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'pipeline' => $pipeline, 'lead' => $lead, 'api' => "/api/w/{$ws->publicId()}"];
    }
});

it('no deja cambiar las reglas de una etapa de otro espacio de trabajo', function () {
    $a = $this->a;
    $b = $this->b;
    $this->actingAs($b->owner)->putJson("{$a->api}/leads/pipelines/{$a->pipeline->publicId()}/stages/contacted", ['goal' => 'Robado'])->assertNotFound();
    $this->actingAs($b->owner)->putJson("{$b->api}/leads/pipelines/{$a->pipeline->publicId()}/stages/contacted", ['goal' => 'Robado'])->assertNotFound();

    $saved = LeadPipeline::query()->withoutGlobalScopes()->findOrFail($a->pipeline->id);
    expect(StageRules::for($saved, 'contacted')['goal'])->toBe('Lo de a');
    // El tablero de B solo trae lo suyo.
    $cols = collect($this->actingAs($b->owner)->getJson("{$b->api}/leads/board")->assertOk()->json('columns'))->keyBy('key');
    expect($cols['contacted']['rules']['goal'])->toBe('Lo de b');
});

it('no deja escribirles uno por uno ni crear automatizaciones con la etapa de otro espacio de trabajo', function () {
    $a = $this->a;
    $b = $this->b;
    $this->actingAs($b->owner)->getJson("{$b->api}/one-by-one?source=".urlencode('stage:'.$a->pipeline->publicId().':contacted'))->assertNotFound();
    $this->actingAs($b->owner)->postJson("{$b->api}/flows", ['name' => 'X', 'lead_stage' => ['pipeline' => $a->pipeline->publicId(), 'stage' => 'contacted']])
        ->assertUnprocessable()->assertJsonValidationErrors('lead_stage');
});

it('el aviso de lead calificado solo usa el destino de Meta de su espacio de trabajo', function () {
    $a = $this->a;
    $b = $this->b;
    app(CurrentWorkspace::class)->run($a->ws, fn () => AdDestination::query()->create([
        'workspace_id' => $a->ws->id, 'platform' => Platform::Meta, 'name' => 'Meta A', 'config' => ['dataset_id' => '111111111111111', 'access_token' => 'EAAB-a'],
        'mode' => DestinationMode::Full, 'status' => 'active',
    ]));

    app(CurrentWorkspace::class)->run($b->ws, fn () => (new SendQualifiedLead($b->ws->id, $b->lead->id))->handle(app(MetaCapiTarget::class)));
    expect(Http::recorded())->toHaveCount(0)
        ->and(Lead::query()->withoutGlobalScopes()->whereKey($b->lead->id)->value('qualified_conversion_at'))->toBeNull();

    // Un lead de B pedido desde el contexto de A no existe para A.
    app(CurrentWorkspace::class)->run($a->ws, fn () => (new SendQualifiedLead($a->ws->id, $b->lead->id))->handle(app(MetaCapiTarget::class)));
    expect(Http::recorded())->toHaveCount(0);
});
