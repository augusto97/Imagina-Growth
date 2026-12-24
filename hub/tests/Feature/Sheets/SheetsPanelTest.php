<?php

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Sheets\Data\SheetCell;
use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Data\SheetColumn;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Testing\FakeSheets;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Elegir una hoja y su pestaña desde el panel (0.90.0, docs/diseno/conexiones-abiertas.md §2.1), y el Google Sheets de mentira que usan
 * las demás pruebas.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/sheets";
    $this->sheets = FakeSheets::install()->connect($this->ws->id);
    $this->link = fn (string $file, string $name, array $more = []) => ($this->in)(fn () => SheetLink::query()->create($more + ['workspace_id' => $this->ws->id, 'use' => 'export', 'subject' => 'leads',
        'file_id' => $file, 'file_name' => $name, 'tab_id' => 0, 'tab_name' => 'Interesados', 'columns' => []]));
});

it('dice si hay cuenta y las hojas que ya se usan aquí, sin llamar a Google', function () {
    ($this->link)('hoja_uno_1', 'Mis clientes');
    ($this->link)('hoja_uno_1', 'Mis clientes', ['subject' => 'sales']);
    ($this->link)('hoja_dos_2', 'Precios', ['use' => 'lookup', 'subject' => null]);
    ($this->in)(fn () => OAuthConnection::query()->create(['workspace_id' => $this->ws->id, 'provider' => ConnectionProvider::Google, 'subject' => SheetsConnection::SUBJECT,
        'status' => 'active', 'account_name' => 'tienda@gmail.com', 'scopes' => [SheetsConnection::SCOPE], 'credentials' => ['access_token' => 'secreto-de-google']]));

    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk()->assertJsonPath('connected', true)->assertJsonPath('account', 'tienda@gmail.com');
    expect(collect($res->json('files'))->pluck('name')->all())->toBe(['Precios', 'Mis clientes'])->and($res->getContent())->not->toContain('secreto-de-google')
        ->and($res->json('uses'))->toBe(['exports' => 2, 'broken' => 0, 'actions' => 1])
        ->and($this->sheets->calls)->toBe([]);
    ($this->in)(fn () => SheetLink::query()->where('subject', 'sales')->update(['status' => 'broken', 'problem' => 'gone']));
    ($this->in)(fn () => SheetLink::query()->where('use', 'lookup')->update(['status' => 'off']));
    expect($this->getJson($this->api)->json('uses'))->toBe(['exports' => 2, 'broken' => 1, 'actions' => 0]);

    $this->sheets->disconnect($this->ws->id);
    $this->getJson($this->api)->assertOk()->assertJsonPath('connected', false);
});

it('muestra las pestañas de una hoja y sus primeras filas con los títulos aparte', function () {
    $id = $this->sheets->file('Precios', ['Lista' => [['Producto', 'Precio'], ['Cemento gris', '$ 32.000'], ['Arena', '$ 9.000'], ['Ladrillo', '$ 1.200'], ['Cal', '$ 8.000'], ['Yeso', '$ 7.000'], ['Teja', '$ 21.000']], 'Domicilios' => []]);
    $tabs = $this->actingAs($this->owner)->getJson("{$this->api}/files/{$id}")->assertOk()->assertJsonPath('file.name', 'Precios')->json('file.tabs');
    expect(array_column($tabs, 'name'))->toBe(['Lista', 'Domicilios']);

    $res = $this->getJson("{$this->api}/files/{$id}/tabs/{$tabs[0]['id']}")->assertOk()->assertJsonPath('titles', ['Producto', 'Precio']);
    expect($res->json('rows'))->toHaveCount(5)->and($res->json('rows.0'))->toBe(['Cemento gris', '$ 32.000']);
    $this->getJson("{$this->api}/files/{$id}/tabs/{$tabs[1]['id']}")->assertOk()->assertExactJson(['titles' => [], 'rows' => []]);
});

it('crea una hoja con sus títulos', function () {
    $file = $this->actingAs($this->owner)->postJson("{$this->api}/files", ['name' => 'Citas de la tienda', 'tab' => 'Citas', 'columns' => [['title' => 'Fecha', 'kind' => 'datetime'], ['title' => 'Cliente']]])->assertCreated()->json('file');
    expect($file['name'])->toBe('Citas de la tienda')->and($file['tabs'][0]['name'])->toBe('Citas')->and($this->sheets->read($file['id']))->toBe([['Fecha', 'Cliente']]);

    $this->postJson("{$this->api}/files", ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson("{$this->api}/files", ['name' => 'X', 'columns' => [['title' => 'A', 'kind' => 'formula']]])->assertStatus(422)->assertJsonValidationErrors('columns.0.kind');
});

it('una falla de Google se dice con su motivo y qué hacer', function () {
    $id = $this->sheets->file('Precios', ['Lista' => [['Producto']]]);
    foreach (['gone' => 'Elige otra', 'forbidden' => 'permiso de editarla', 'busy' => 'vuelve a intentarlo'] as $reason => $words) {
        $this->sheets->fail($reason);
        $res = $this->actingAs($this->owner)->getJson("{$this->api}/files/{$id}")->assertStatus(422)->assertJsonPath('reason', $reason)->assertJsonPath('code', 'sheets_'.$reason);
        expect($res->json('message'))->toContain($words);
    }
    $this->getJson("{$this->api}/files/{$id}/tabs/12345")->assertStatus(422)->assertJsonPath('reason', 'tab');
    $this->getJson("{$this->api}/files/no_es_una_hoja")->assertStatus(422)->assertJsonPath('reason', 'gone');
    $this->getJson("{$this->api}/files/..%2F..%2Fotro")->assertNotFound();
});

it('solo quien administra el negocio elige hojas', function () {
    $id = $this->sheets->file('Precios', ['Lista' => [['Producto']]]);
    foreach ([WorkspaceRole::Agent, WorkspaceRole::Marketing, WorkspaceRole::Viewer] as $role) {
        $this->actingAs($this->addMember($this->ws, $role, true));
        $this->getJson($this->api)->assertForbidden();
        $this->getJson("{$this->api}/files/{$id}")->assertForbidden();
        $this->getJson("{$this->api}/files/{$id}/tabs/0")->assertForbidden();
        $this->postJson("{$this->api}/files", ['name' => 'Otra'])->assertForbidden();
    }
    expect($this->sheets->calls)->toBe([]);
});

it('una hoja que se rompe avisa una vez, se arregla sola si vuelve, y la que apagó una persona sigue apagada', function () {
    $link = ($this->link)('hoja_uno_1', 'Mis clientes');
    ($this->in)(function () use ($link) {
        expect($link->publicId())->toStartWith('shl_')->and($link->isOn())->toBeTrue();
        expect($link->broke(new SheetsError('gone')))->toBeTrue()->and($link->broke(new SheetsError('gone')))->toBeFalse()
            ->and($link->broke('column_missing', 'Teléfono'))->toBeTrue()->and($link->fresh()->only(['status', 'problem', 'problem_detail']))->toBe(['status' => 'broken', 'problem' => 'column_missing', 'problem_detail' => 'Teléfono']);
        $link->works();
        expect($link->fresh()->only(['status', 'problem', 'problem_detail']))->toBe(['status' => 'on', 'problem' => null, 'problem_detail' => null])->and($link->used_at)->not->toBeNull();
        $link->forceFill(['status' => 'off'])->save();
        $link->works();
        expect($link->fresh()->status)->toBe('off');
    });
});

it('el Google Sheets de las pruebas se comporta como el de verdad', function () {
    $ws = $this->ws->id;
    $id = $this->sheets->file('Ventas', ['Ventas' => [['Fecha', 'Cliente', 'Código'], ['1/12/2026', 'Ana', 'ig_1'], ['2/12/2026', 'Luis', 'ig_2']]]);
    $this->sheets->change($ws, $id, 0, new SheetChanges([new SheetCell(2, 1, 'Luis P.')], [[SheetDate::day(CarbonImmutable::parse('2026-12-24')), 'Eva', 'ig_3']]));
    expect($this->sheets->read($id))->toBe([['Fecha', 'Cliente', 'Código'], ['1/12/2026', 'Ana', 'ig_1'], ['2/12/2026', 'Luis P.', 'ig_2'], ['24/12/2026', 'Eva', 'ig_3']])
        ->and($this->sheets->columns($ws, $id, 0, [2, 9], 100))->toBe([2 => ['Código', 'ig_1', 'ig_2', 'ig_3'], 9 => ['', '', '', '']]);

    // La persona la ordena, le cambia el nombre a la pestaña y agrega otra.
    $this->sheets->edit($id, 0, fn (array $rows): array => [$rows[0], $rows[3], $rows[2], $rows[1]]);
    $this->sheets->renameTab($id, 'Ventas', 'Diciembre');
    $tab = $this->sheets->addTab($ws, $id, 'diciembre', [new SheetColumn('Fecha')]);
    expect($this->sheets->rows($ws, $id, 0, 2, 2))->toBe([['Fecha', 'Cliente'], ['24/12/2026', 'Eva']])->and($tab->name)->toBe('diciembre 2')
        ->and($this->sheets->open($ws, $id)->tab(0)?->name)->toBe('Diciembre');

    // Una fila que ya no está: no queda nada escrito.
    expect(fn () => $this->sheets->change($ws, $id, 0, new SheetChanges([new SheetCell(1, 1, 'Eva R.'), new SheetCell(50, 1, 'Nadie')])))->toThrow(SheetsError::class)
        ->and($this->sheets->read($id)[1][1])->toBe('Eva');
    $this->sheets->fail('busy', 2);
    expect(fn () => $this->sheets->open($ws, $id))->toThrow(SheetsError::class)->and(fn () => $this->sheets->open($ws, $id))->toThrow(SheetsError::class)
        ->and($this->sheets->open($ws, $id)->name)->toBe('Ventas');
    $this->sheets->removeTab($id, 'Diciembre');
    expect(fn () => $this->sheets->rows($ws, $id, 0, 5, 5))->toThrow(SheetsError::class);
});
