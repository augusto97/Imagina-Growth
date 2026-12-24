<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Los permisos de lo que hace el agente (0.90.0, docs/diseno/conexiones-abiertas.md §5): un negocio no ve ni cambia los de otro, ni con el
 * id de una de sus acciones.
 */
beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $action = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            AgentSettings::query()->create(['workspace_id' => $ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(),
                'charges' => ['enabled' => true, 'items' => [['key' => 'c1', 'concept' => "Consulta {$k}", 'amount' => '80000', 'kind' => 'payment']]], 'permissions' => $k === 'a' ? ['charge' => 'team'] : null]);

            return AgentAction::query()->create(['workspace_id' => $ws->id, 'key' => 'reservar', 'name' => "Reservar en {$k}", 'kind' => 'write', 'permission' => 'customer', 'when' => 'Cuando quiera ir.', 'fields' => [],
                'request' => ['method' => 'POST', 'url' => 'https://erp.test/reservas', 'headers' => [], 'body' => '{}'], 'auth_type' => 'none', 'status' => 'active', 'version_hash' => 'v1', 'tested_hash' => 'v1', 'test_result' => ['ok' => true]]);
        });
        $this->{$k} = compact('owner', 'ws', 'action');
    }
    $this->api = fn (string $k): string => '/api/w/'.$this->{$k}['ws']->publicId().'/agent/permissions';
    $this->saved = fn (string $k): ?array => app(CurrentWorkspace::class)->run($this->{$k}['ws'], fn () => AgentSettings::query()->sole()->permissions);
});

it('cada negocio lee los suyos', function () {
    $of = fn (string $k): string => (string) json_encode($this->actingAs($this->{$k}['owner'])->getJson(($this->api)($k))->assertOk()->json(), JSON_UNESCAPED_UNICODE);
    expect($of('a'))->toContain('Consulta a')->not->toContain('Consulta b')->and($of('b'))->toContain('Consulta b')->not->toContain('Consulta a');
    $this->actingAs($this->b['owner'])->getJson(($this->api)('a'))->assertNotFound();
});

it('cambiar uno no toca los de otro, ni con el id de su acción', function () {
    $this->actingAs($this->b['owner'])->putJson(($this->api)('b').'/charge', ['mode' => 'customer'])->assertOk();
    expect(($this->saved)('a'))->toBe(['charge' => 'team'])->and(($this->saved)('b'))->toBe(['charge' => 'customer']);
    $this->actingAs($this->b['owner'])->putJson(($this->api)('b').'/'.$this->a['action']->publicId(), ['mode' => 'off'])->assertNotFound();
    $this->actingAs($this->b['owner'])->putJson(($this->api)('a').'/charge', ['mode' => 'customer'])->assertNotFound();
    $action = app(CurrentWorkspace::class)->run($this->a['ws'], fn () => AgentAction::query()->sole());
    expect($action->status)->toBe('active')->and($action->permission)->toBe('customer');
    // Lo que quedó en la actividad es del negocio que lo cambió.
    expect(app(CurrentWorkspace::class)->run($this->a['ws'], fn () => AuditLog::query()->where('action', 'agent.permission_changed')->count()))->toBe(0);
});

it('quien tiene los dos negocios cambia el del que está mirando', function () {
    $this->a['ws']->users()->attach($this->b['owner']->id, ['role' => WorkspaceRole::Owner->value]);
    $this->actingAs($this->b['owner'])->putJson(($this->api)('a').'/charge', ['mode' => 'customer'])->assertOk();
    expect(($this->saved)('a'))->toBe(['charge' => 'customer'])->and(($this->saved)('b'))->toBeNull();
});
