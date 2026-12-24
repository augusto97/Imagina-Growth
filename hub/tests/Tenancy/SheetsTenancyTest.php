<?php

use App\Domain\Capture\Models\SiteForm;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Testing\FakeSheets;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Las hojas (0.90.0) son de cada negocio: ni se ven las de otro ni se usa su cuenta de Google.
 */

beforeEach(function () {
    $this->sheets = FakeSheets::install();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        app(CurrentWorkspace::class)->run($ws, fn () => SheetLink::query()->create(['workspace_id' => $ws->id, 'use' => 'export', 'subject' => 'leads', 'file_id' => "hoja_de_{$k}", 'file_name' => "Clientes {$k}",
            'tab_id' => 0, 'tab_name' => 'Interesados', 'columns' => []]));
        $this->{$k} = (object) compact('ws', 'owner');
    }
});

it('cada negocio ve solo sus hojas y solo su cuenta', function () {
    $this->sheets->connect($this->a->ws->id);
    $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/sheets")->assertOk()->assertJsonPath('connected', true)->assertJsonPath('files', [['id' => 'hoja_de_a', 'name' => 'Clientes a']]);
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/sheets")->assertOk()->assertJsonPath('connected', false)->assertJsonPath('files', [['id' => 'hoja_de_b', 'name' => 'Clientes b']]);
    // La cuenta de A no abre nada desde B, aunque sepa el id.
    $id = $this->sheets->file('Privada', ['Hoja 1' => [['Cliente'], ['Ana']]]);
    $this->getJson("/api/w/{$this->b->ws->publicId()}/sheets/files/{$id}")->assertStatus(422)->assertJsonPath('reason', 'auth');
    expect(fn () => $this->sheets->rows($this->b->ws->id, $id, 0, 5, 5))->toThrow(SheetsError::class);
});

it('nadie entra a las hojas de otro negocio', function () {
    foreach (['sheets', 'sheets/files/hoja_de_a', 'sheets/files/hoja_de_a/tabs/0', 'sheets/exports', 'sheets/exports/choices', 'sheets/exports/preview?subject=leads'] as $path) {
        $this->actingAs($this->b->owner)->getJson("/api/w/{$this->a->ws->publicId()}/{$path}")->assertNotFound();
    }
    foreach (['sheets/files' => ['name' => 'Otra'], 'sheets/exports' => ['subject' => 'leads', 'days' => 0], 'sheets/picker' => []] as $path => $body) {
        $this->actingAs($this->b->owner)->postJson("/api/w/{$this->a->ws->publicId()}/{$path}", $body)->assertNotFound();
    }
    expect($this->sheets->calls)->toBe([]);
});

it('desde un negocio no se ve ni se cambia lo que otro guarda, aunque se sepa el id', function () {
    foreach (['a', 'b'] as $k) {
        $this->sheets->connect($this->{$k}->ws->id);
    }
    $api = "/api/w/{$this->b->ws->publicId()}/sheets/exports";
    $theirs = SheetLink::withoutWorkspaceScope()->where('workspace_id', $this->a->ws->id)->sole();
    $pipeline = app(CurrentWorkspace::class)->run($this->a->ws, fn () => LeadPipeline::query()->create(['workspace_id' => $this->a->ws->id, 'name' => 'Secreto', 'is_default' => true, 'stages' => []]));
    $form = app(CurrentWorkspace::class)->run($this->a->ws, fn () => SiteForm::query()->create(['workspace_id' => $this->a->ws->id, 'site_id' => '01J00000000000000000000001', 'form_plugin' => 'wpforms', 'form_id' => '1', 'name' => 'Secreto', 'last_at' => now()]));

    $this->actingAs($this->b->owner);
    expect(array_column($this->getJson($api)->assertOk()->json('data'), 'id'))->not->toContain($theirs->publicId())->and($this->getJson("{$api}/choices")->assertOk()->getContent())->not->toContain('Secreto');
    $this->getJson("{$api}/preview?subject=leads&pipeline_id={$pipeline->publicId()}")->assertUnprocessable();
    $this->getJson("{$api}/preview?subject=form&form=site&form_id={$form->publicId()}")->assertUnprocessable();
    $this->postJson($api, ['subject' => 'form', 'form' => 'site', 'form_id' => $form->publicId(), 'days' => 0])->assertUnprocessable();
    $this->patchJson("{$api}/{$theirs->publicId()}", ['status' => 'off'])->assertNotFound();
    $this->postJson("{$api}/{$theirs->publicId()}/fix", ['fix' => 'retry'])->assertNotFound();
    $this->deleteJson("{$api}/{$theirs->publicId()}")->assertNotFound();
    expect($theirs->refresh()->status)->toBe('on')->and($this->sheets->calls)->toBe([]);
});
