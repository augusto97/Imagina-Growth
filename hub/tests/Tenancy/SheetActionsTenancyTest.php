<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSheetRow;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Testing\FakeSheets;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Las acciones de hojas (0.90.0) son de cada negocio: ni se ven, ni se prueban, ni se cambian desde otro, y las maneja quien administra.
 */

beforeEach(function () {
    $this->sheets = FakeSheets::install();
    $this->file = $this->sheets->file('Precios', ['Hoja 1' => [['Producto', 'Precio'], ['Arena', '$ 5.000']]]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $this->sheets->connect($ws->id);
        $action = app(CurrentWorkspace::class)->run($ws, function () use ($ws): AgentAction {
            $action = AgentAction::query()->create(['workspace_id' => $ws->id, 'key' => 'precios', 'type' => 'sheet_lookup', 'name' => 'Precios', 'kind' => 'read', 'when' => 'x', 'fields' => [], 'request' => [], 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]);
            $link = SheetLink::query()->create(['workspace_id' => $ws->id, 'use' => 'lookup', 'subject' => 'action', 'subject_id' => $action->id, 'file_id' => $this->file, 'file_name' => 'Precios', 'tab_id' => 0, 'tab_name' => 'Hoja 1',
                'columns' => [['title' => 'Producto', 'n' => 1, 'of' => 1, 'search' => true]]]);
            AgentSheetRow::query()->create(['id' => str_pad($ws->id[25], 26, '0', STR_PAD_LEFT), 'workspace_id' => $ws->id, 'action_id' => $action->id, 'sheet_link_id' => $link->id, 'code' => 'AAAA-AAAA', 'digest' => str_repeat('a', 64), 'status' => 'written']);

            return $action;
        });
        $this->{$k} = (object) (compact('ws', 'owner', 'action') + ['api' => "/api/w/{$ws->publicId()}/agent"]);
    }
    $this->draft = ['type' => 'sheet_lookup', 'name' => 'Precios', 'when' => 'x', 'sheet' => ['file_id' => $this->file, 'file_name' => 'Precios', 'tab_id' => 0, 'tab_name' => 'Hoja 1'],
        'columns' => [['title' => 'Producto', 'search' => true], ['title' => 'Precio']]];
});

it('la acción de otro negocio no existe, ni por su id ni entrando al otro', function () {
    $other = $this->b->action->publicId();
    $this->actingAs($this->a->owner);
    $this->putJson("{$this->a->api}/sheet-actions/{$other}", $this->draft)->assertNotFound();
    $this->postJson("{$this->a->api}/actions/{$other}/refresh")->assertNotFound();
    $this->getJson("{$this->a->api}/sheet-actions/table?file={$this->file}&tab=0&action={$other}")->assertNotFound();
    foreach ([['get', "sheet-actions/table?file={$this->file}&tab=0"], ['post', 'sheet-actions/search'], ['post', 'sheet-actions/note'], ['post', 'sheet-actions/unnote'], ['post', 'sheet-actions'], ['put', "sheet-actions/{$other}"], ['post', "actions/{$other}/refresh"]] as [$verb, $path]) {
        $this->json($verb, "{$this->b->api}/{$path}", $verb === 'get' ? [] : $this->draft)->assertNotFound();
    }
    expect($this->sheets->calls)->toBe([]);
});

it('lo que se probó en un negocio no vale en otro', function () {
    $this->actingAs($this->a->owner)->postJson("{$this->a->api}/sheet-actions/search", $this->draft + ['query' => 'arena'])->assertOk()->assertJsonPath('found', true);
    $this->postJson("{$this->a->api}/sheet-actions", $this->draft + ['activate' => true])->assertCreated();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/sheet-actions", $this->draft + ['activate' => true])->assertStatus(422)->assertJsonValidationErrors('tested');
    expect(app(CurrentWorkspace::class)->run($this->b->ws, fn () => [AgentAction::query()->count(), SheetLink::query()->count(), AgentSheetRow::query()->count()]))->toBe([1, 1, 1]);
});

it('las maneja quien administra el negocio, no cualquiera del equipo', function () {
    $agent = $this->addMember($this->a->ws, WorkspaceRole::Agent);
    $this->actingAs($agent);
    foreach ([['get', "sheet-actions/table?file={$this->file}&tab=0"], ['post', 'sheet-actions/search'], ['post', 'sheet-actions/note'], ['post', 'sheet-actions/unnote'], ['post', 'sheet-actions'],
        ['put', "sheet-actions/{$this->a->action->publicId()}"], ['post', "actions/{$this->a->action->publicId()}/refresh"]] as [$verb, $path]) {
        $this->json($verb, "{$this->a->api}/{$path}", $verb === 'get' ? [] : $this->draft)->assertForbidden();
    }
    expect($this->sheets->calls)->toBe([]);
});
