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

it('los motivos, sus textos agrupados y el informe son de cada negocio', function () {
    [$a, $b] = [$this->a, $this->b];
    foreach ([$a, $b] as $w) {
        Lead::query()->withoutGlobalScopes()->whereKey($w->lead->id)->update(['stage' => 'lost', 'lost_at' => now()->subDay(), 'lost_reason' => 'Muy caro', 'value_ws' => '1000']);
        $this->actingAs($w->owner)->putJson("{$w->api}/leads/lost-reasons", ['on' => true])->assertOk();
    }
    foreach (['leads/lost-reasons', 'leads/lost-reasons/groups', 'leads/lost'] as $path) {
        $this->actingAs($b->owner)->getJson("{$a->api}/{$path}")->assertNotFound();
    }
    $this->putJson("{$a->api}/leads/lost-reasons", ['on' => false])->assertNotFound();
    $this->patchJson("{$b->api}/leads/{$a->lead->publicId()}/lost-reason", ['lost_reason_key' => 'price'])->assertNotFound();

    // Lo que agrupa uno no toca lo del otro, y tampoco lo puede deshacer.
    $this->getJson("{$b->api}/leads/lost-reasons/groups")->assertOk()->assertJsonPath('total', 1);
    $this->postJson("{$b->api}/leads/lost-reasons/groups", ['groups' => [['key' => 'price', 'texts' => ['Muy caro']]]])->assertOk()->assertJsonPath('changed', 1);
    $key = fn (object $w) => Lead::query()->withoutGlobalScopes()->findOrFail($w->lead->id)->lost_reason_key;
    expect($key($b))->toBe('price')->and($key($a))->toBeNull();
    $batch = Lead::query()->withoutGlobalScopes()->findOrFail($b->lead->id)->lost_reason_batch;
    $this->actingAs($a->owner)->deleteJson("{$a->api}/leads/lost-reasons/groups/{$batch}")->assertOk()->assertJsonPath('changed', 0);
    expect($key($b))->toBe('price')
        ->and($this->getJson("{$a->api}/leads/lost")->assertOk()->json('total'))->toBe(['count' => 1, 'value' => '1000.00'])
        ->and($this->getJson("{$a->api}/leads/lost-reasons")->json('reasons.0'))->toMatchArray(['key' => 'price', 'used' => 0]);
});
