<?php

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
    foreach (['sheets', 'sheets/files/hoja_de_a', 'sheets/files/hoja_de_a/tabs/0'] as $path) {
        $this->actingAs($this->b->owner)->getJson("/api/w/{$this->a->ws->publicId()}/{$path}")->assertNotFound();
    }
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->a->ws->publicId()}/sheets/files", ['name' => 'Otra'])->assertNotFound();
    expect($this->sheets->calls)->toBe([]);
});
