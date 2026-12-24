<?php

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Aislamiento de «Traer mi embudo» (0.92.0, hub/CLAUDE.md §4): un negocio no ve, no cambia, no trae ni deshace lo que otro está trayendo,
 * no usa sus embudos ni su gente, y el mismo archivo en los dos entra en cada uno sin mezclar a nadie.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Storage::fake('local');
    $this->csv = "ID,Nombre,Celular,Etapa,Valor,Fecha\r\n1,Ana Ruiz,3001234567,Nuevo,100000,25/11/2026\r\n2,Sin forma,,Nuevo,,25/11/2026\r\n";
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = ['ws' => $ws, 'owner' => $owner, 'url' => "/api/w/{$ws->publicId()}/leads/imports", 'pipeline' => app(CurrentWorkspace::class)->run($ws, fn () => Pipelines::default($ws->id)->publicId())];
        $this->{$k}['id'] = $this->actingAs($owner)->post($this->{$k}['url'], ['source' => 'other', 'file' => UploadedFile::fake()->createWithContent('negocios.csv', $this->csv)], ['Accept' => 'application/json'])->assertCreated()->json('id');
    }
});

it('nada de lo que otro negocio está trayendo se abre, se cambia ni se borra', function () {
    $theirs = "{$this->a['url']}/{$this->b['id']}";
    $this->actingAs($this->a['owner']);
    $this->getJson($theirs)->assertNotFound();
    $this->patchJson($theirs, ['existing' => 'keep'])->assertNotFound();
    $this->post($theirs.'/people', ['file' => UploadedFile::fake()->createWithContent('c.csv', $this->csv)], ['Accept' => 'application/json'])->assertNotFound();
    foreach (['check', 'start', 'undo'] as $action) {
        $this->postJson("{$theirs}/{$action}")->assertNotFound();
    }
    $this->getJson($theirs.'/issues')->assertNotFound();
    $this->deleteJson($theirs)->assertNotFound();
    $this->getJson("{$this->b['url']}/{$this->b['id']}")->assertNotFound();
    expect($this->getJson($this->a['url'])->assertOk()->json('data.*.id'))->toBe([$this->a['id']]);
});

it('no se puede mandar nada a un embudo ni a una persona de otro negocio', function () {
    $mine = "{$this->a['url']}/{$this->a['id']}";
    $this->actingAs($this->a['owner']);
    $this->patchJson($mine, ['pipelines' => [['name' => '', 'to' => $this->b['pipeline']]]])->assertUnprocessable();
    $this->patchJson($mine, ['owners' => [['name' => 'Ana', 'to' => $this->b['owner']->publicId()]]])->assertUnprocessable();
    expect(array_column($this->getJson($mine)->json('here.team'), 'id'))->toBe([$this->a['owner']->publicId()])->and(array_column($this->getJson($mine)->json('here.pipelines'), 'id'))->toBe([$this->a['pipeline']]);
});

it('el mismo archivo en dos negocios entra en cada uno, y deshacer en uno no toca el otro', function () {
    foreach (['a', 'b'] as $k) {
        $url = "{$this->{$k}['url']}/{$this->{$k}['id']}";
        $this->actingAs($this->{$k}['owner']);
        // Ninguno sabe que el otro trajo ese mismo archivo.
        $this->getJson($url)->assertJsonPath('same_file', null);
        $this->postJson($url.'/check')->assertOk()->assertJsonPath('preview.totals.open', 1)->assertJsonPath('preview.totals.known', 0);
        $this->postJson($url.'/start')->assertAccepted()->assertJsonPath('status', 'completed')->assertJsonPath('totals.new_people', 1);
    }
    $of = fn (string $k, string $table) => DB::table($table)->where('workspace_id', $this->{$k}['ws']->id)->count();
    expect([$of('a', 'leads'), $of('b', 'leads'), $of('a', 'contacts'), $of('b', 'contacts'), $of('a', 'lead_import_rows'), $of('b', 'lead_import_rows')])->toBe([1, 1, 1, 1, 1, 1]);

    $this->actingAs($this->b['owner'])->postJson("{$this->b['url']}/{$this->b['id']}/undo")->assertAccepted()->assertJsonPath('status', 'undone');
    expect([$of('a', 'leads'), $of('b', 'leads'), $of('a', 'contacts'), $of('b', 'contacts')])->toBe([1, 0, 1, 0])
        ->and(app(CurrentWorkspace::class)->run($this->a['ws'], fn () => [Lead::query()->sole()->imported_at !== null, LeadImport::query()->sole()->status]))->toBe([true, 'completed'])
        ->and(Storage::disk('local')->allFiles("imports/{$this->a['ws']->id}"))->not->toBe([])->and(Storage::disk('local')->allFiles("imports/{$this->b['ws']->id}"))->toBe([]);
});
