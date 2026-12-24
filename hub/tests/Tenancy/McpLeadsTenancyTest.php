<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Actions\AddLeadNote;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Tenancy\CurrentWorkspace;

require_once dirname(__DIR__).'/Feature/Api/ApiHelpers.php';

/*
 * Los leads y las tareas desde Claude o ChatGPT (0.90.0, hub/CLAUDE.md §4): una conexión solo ve y cambia los de su espacio de trabajo.
 * El lead, la tarea, la persona, el embudo y el compañero de otro negocio no existen, tampoco por su id.
 */
beforeEach(function () {
    apiEntitlements(perMinute: 1000);
    FakeMessageDispatcher::install();
    FakeAiGateway::install()->enabled = false;
    foreach (['a' => 'Ana', 'b' => 'Berta'] as $k => $name) {
        $owner = $this->userWith2fa(['name' => "Persona {$k}"]);
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$lead, $task, $funnel] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $owner, $name, $k) {
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'email' => "{$k}@correo.test", 'first_name' => $name, 'last_name' => 'Ruiz', 'country' => 'CO']);
            $lead = Lead::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'stage' => 'new', 'source' => ['channel' => 'manual'], 'score' => 10, 'temperature' => 'cold', 'service' => "Servicio de {$k}"]);
            app(AddLeadNote::class)->handle(new LeadViewer($owner->id, true), $lead, "Secreto de {$k}");
            $task = LeadTask::query()->create(['workspace_id' => $ws->id, 'lead_id' => $lead->id, 'contact_id' => $contact->id, 'owner_id' => $owner->id, 'kind' => 'task', 'title' => "Tarea de {$k}", 'due_at' => now()->addDay(), 'status' => 'open']);

            return [$lead, $task, Pipelines::default($ws->id)];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'lead', 'task', 'funnel');
    }
    [$token, $client] = apiToken($this->a->ws, ['leads:read', 'leads:write', 'contacts:pii'], 'mcp', 'Claude');
    $client->forceFill(['user_id' => $this->a->owner->id])->save();
    $this->tool = fn (string $name, array $args = []) => $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $args]], apiHeaders($token))->assertOk();
});

it('una conexión no ve los leads ni las tareas de otro negocio', function () {
    foreach (['list_leads' => ['status' => 'all'], 'list_tasks' => ['status' => 'all'], 'get_lead' => ['lead_id' => $this->a->lead->publicId()]] as $name => $args) {
        $text = (string) ($this->tool)($name, $args)->assertJsonPath('result.isError', false)->json('result.content.0.text');
        expect($text)->toContain('Ana Ruiz')->not->toContain('Berta')->not->toContain($this->b->lead->publicId())->not->toContain($this->b->task->publicId())->not->toContain('Secreto de b')
            ->not->toContain('Persona b')->not->toContain($this->b->ws->publicId());
    }
});

it('nada de otro negocio existe por su id', function (string $name, Closure $args) {
    $res = ($this->tool)($name, $args->call($this))->assertJsonPath('result.isError', true);
    expect((string) $res->json('result.content.0.text'))->not->toContain('Berta')->not->toContain('Persona b')->not->toContain('Negocio b');

    [$lead, $task, $logs, $leads] = app(CurrentWorkspace::class)->run($this->b->ws, fn () => [Lead::query()->findOrFail($this->b->lead->id), LeadTask::query()->findOrFail($this->b->task->id), LeadActivity::query()->count(), Lead::query()->count()]);
    expect($lead->only(['stage', 'value_ws', 'owner_id', 'service', 'next_step']))->toBe(['stage' => 'new', 'value_ws' => null, 'owner_id' => null, 'service' => 'Servicio de b', 'next_step' => null])
        ->and($task->status)->toBe('open')->and($logs)->toBe(1)->and($leads)->toBe(1)
        ->and(app(CurrentWorkspace::class)->run($this->a->ws, fn () => [Lead::query()->count(), Lead::query()->sole()->only(['stage', 'owner_id'])]))->toBe([1, ['stage' => 'new', 'owner_id' => null]]);
})->with([
    'verlo' => ['get_lead', fn () => ['lead_id' => $this->b->lead->publicId()]],
    'moverlo' => ['update_lead', fn () => ['lead_id' => $this->b->lead->publicId(), 'stage' => 'won', 'value' => 900000]],
    'cambiarlo' => ['update_lead', fn () => ['lead_id' => $this->b->lead->publicId(), 'service' => 'Otro', 'next_step' => 'Llamar']],
    'deshacer un cambio' => ['update_lead', fn () => ['lead_id' => $this->b->lead->publicId(), 'undo' => true]],
    'anotarle algo' => ['add_lead_note', fn () => ['lead_id' => $this->b->lead->publicId(), 'text' => 'Hola']],
    'ponerle una tarea' => ['create_task', fn () => ['lead_id' => $this->b->lead->publicId(), 'title' => 'Llamar', 'due_at' => now()->addDay()->toDateString()]],
    'ver sus tareas' => ['list_tasks', fn () => ['lead_id' => $this->b->lead->publicId()]],
    'completar su tarea' => ['complete_task', fn () => ['task_id' => $this->b->task->publicId()]],
    'agregar a su cliente' => ['create_lead', fn () => ['contact_id' => 'ct_'.$this->b->lead->contact_id]],
    'su embudo' => ['update_lead', fn () => ['lead_id' => $this->a->lead->publicId(), 'funnel' => $this->b->funnel->publicId()]],
    'ver su embudo' => ['list_leads', fn () => ['funnel' => $this->b->funnel->publicId()]],
    'dárselo a alguien de ese negocio' => ['update_lead', fn () => ['lead_id' => $this->a->lead->publicId(), 'owner' => $this->b->owner->publicId()]],
]);
