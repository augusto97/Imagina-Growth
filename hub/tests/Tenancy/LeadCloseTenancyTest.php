<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Services\Leads\Close\StageAsks;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * El embudo que se llena solo (0.92.0, hub/CLAUDE.md §4): los datos por etapa, los motivos, cómo le fue a cada llamada y los archivos de un lead
 * no cruzan espacios de trabajo.
 */

beforeEach(function () {
    Http::fake();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Asesorías {$k}");
        [$pipeline, $lead] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $pipeline = Pipelines::default($ws->id);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Ana {$k}", 'email' => "ana{$k}@x.co", 'country' => 'CO']);
            $lead = Lead::query()->create(['workspace_id' => $ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'form', 'last_activity_at' => now()]);
            ContactField::query()->create(['workspace_id' => $ws->id, 'key' => "campo_{$k}", 'label' => "Campo de {$k}", 'type' => 'text', 'source' => 'manual', 'position' => 1]);

            return [$pipeline, $lead];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'pipeline' => $pipeline, 'lead' => $lead, 'api' => "/api/w/{$ws->publicId()}"];
    }
});

it('los datos que pide una etapa son de su negocio, con sus propios campos', function () {
    [$a, $b] = [$this->a, $this->b];
    $asks = ['stages' => ['proposal' => [['field' => 'value', 'must' => true]]]];
    $this->actingAs($b->owner)->getJson("{$a->api}/leads/asks")->assertNotFound();
    $this->putJson("{$a->api}/leads/pipelines/{$a->pipeline->publicId()}/asks", $asks)->assertNotFound();
    $this->putJson("{$b->api}/leads/pipelines/{$a->pipeline->publicId()}/asks", $asks)->assertNotFound();
    // Un campo propio del otro negocio no existe aquí.
    $this->putJson("{$b->api}/leads/pipelines/{$b->pipeline->publicId()}/asks", ['stages' => ['proposal' => [['field' => 'custom.campo_a', 'must' => true]]]])->assertUnprocessable();
    expect(StageAsks::of(LeadPipeline::query()->withoutGlobalScopes()->findOrFail($a->pipeline->id)))->toBe([]);

    $mine = $this->getJson("{$b->api}/leads/asks")->assertOk();
    expect($mine->json('pipelines'))->toHaveCount(1)->and($mine->json('pipelines.0.id'))->toBe($b->pipeline->publicId())
        ->and(collect($mine->json('fields'))->where('custom', true)->pluck('key')->values()->all())->toBe(['custom.campo_b']);
});
