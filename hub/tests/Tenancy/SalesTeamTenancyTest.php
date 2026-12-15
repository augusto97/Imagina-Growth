<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Equipo de ventas (0.54.0, hub/CLAUDE.md §4): el informe por asesor y «Tu ritmo» solo cuentan los leads y las tareas del
 * negocio de la ruta. La misma persona en dos negocios ve en cada uno solo lo de ese, y «Tu ritmo» de alguien de otro
 * negocio es 404.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->shared = $this->userWith2fa();
    foreach (['a' => '900000', 'b' => '300000'] as $k => $value) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->users()->attach($this->shared->id, ['role' => WorkspaceRole::Agent->value]);
        app(CurrentWorkspace::class)->run($ws, function () use ($ws, $value) {
            foreach (['won', 'open'] as $state) {
                $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO']);
                $lead = Lead::query()->create([
                    'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'owner_id' => $this->shared->id, 'stage' => $state === 'won' ? 'won' : 'new',
                    'won_at' => $state === 'won' ? now() : null, 'value_ws' => $state === 'won' ? $value : null, 'origin' => 'whatsapp', 'score' => 30,
                    'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(),
                ]);
                LeadTask::query()->create(['workspace_id' => $ws->id, 'lead_id' => $lead->id, 'contact_id' => $contact->id, 'owner_id' => $this->shared->id,
                    'kind' => 'task', 'title' => 'Llamar', 'status' => 'open', 'due_at' => now()->subDay()]);
            }
        });
        $this->{$k} = compact('owner', 'ws');
    }
});

it('el informe del equipo de un negocio solo cuenta sus leads y tareas', function () {
    foreach (['a' => '900000.00', 'b' => '300000.00'] as $k => $value) {
        $r = $this->actingAs($this->{$k}['owner'])->getJson("/api/w/{$this->{$k}['ws']->publicId()}/leads/team-report")->assertOk();
        $row = collect($r->json('sellers'))->firstWhere('id', $this->shared->publicId());
        expect($row)->toMatchArray(['won' => 1, 'won_value' => $value, 'open' => 1, 'unattended' => 1, 'overdue_tasks' => 2])
            ->and($r->json('totals.won_value'))->toBe($value);
    }
});

it('«Tu ritmo» de la misma persona es distinto en cada negocio, y el de alguien de otro negocio es 404', function () {
    $base = fn (string $k) => "/api/w/{$this->{$k}['ws']->publicId()}/leads/pace";
    $this->actingAs($this->shared)->getJson($base('a'))->assertOk()->assertJsonPath('current.won_value', '900000.00')->assertJsonPath('now.overdue_tasks', 2);
    $this->actingAs($this->shared)->getJson($base('b'))->assertOk()->assertJsonPath('current.won_value', '300000.00');
    // La dueña de A pregunta por la dueña de B: no es de su negocio.
    $this->actingAs($this->a['owner'])->getJson($base('a').'?user='.$this->b['owner']->publicId())->assertNotFound();
    // Y nadie consulta un negocio que no es suyo.
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/leads/team-report")->assertNotFound();
    $this->actingAs($this->a['owner'])->getJson($base('b'))->assertNotFound();
});
