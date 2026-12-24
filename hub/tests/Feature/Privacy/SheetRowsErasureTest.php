<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSheetRow;
use App\Domain\Intelligence\Ai\Agent\Runners\SheetAppendRunner;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetActions;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetDraft;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Testing\FakeSheets;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Lo que el agente anotó de una persona en una hoja del negocio también es suyo (0.90.0, docs/cumplimiento.md §9): sale en la copia de sus
 * datos y, si pide borrarlos, sus filas quedan vacías en la hoja. Si no se puede, el negocio se entera de cuáles son.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (Closure $do) => app(CurrentWorkspace::class)->run($this->ws, $do);
    $this->sheets = FakeSheets::install()->connect($this->ws->id);
    $this->file = $this->sheets->file('Pedidos', ['Hoja 1' => [['Cliente', 'Celular', 'Producto', 'Estado']]]);
    $this->action = ($this->in)(fn () => app(SheetActions::class)->save($this->ws, null, sreDraft($this->file, ['Producto' => 'field']), false, $this->owner->id));
    [$this->ana, $this->luis] = ($this->in)(fn () => array_map(fn (string $name, string $phone): Contact => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $name, 'phone' => $phone]), ['Ana', 'Luis'], ['+573001234567', '+573007654321']));
});

/** @param array<string, string> $columns título => qué lleva */
function sreDraft(string $file, array $columns): SheetDraft
{
    return SheetDraft::read(['type' => 'sheet_append', 'name' => 'Anotar un pedido', 'when' => 'Cuando pida algo.', 'header_row' => 0,
        'sheet' => ['file_id' => $file, 'file_name' => 'Pedidos', 'tab_id' => 0, 'tab_name' => 'Hoja 1'],
        'columns' => array_map(fn (string $title, string $source): array => ['title' => $title, 'source' => $source, 'field' => ['label' => $title]], array_keys($c = ['Cliente' => 'name', 'Celular' => 'phone'] + $columns), $c)]);
}

/** El agente anota algo de esa persona; devuelve el código. */
function sreNote($test, Contact $who, string $product): string
{
    return ($test->in)(function () use ($test, $who, $product): string {
        $action = AgentAction::query()->withTrashed()->with('sheetLink')->findOrFail($test->action->id);

        return app(SheetAppendRunner::class)->run(ActionCall::for($action, ['producto' => $product], $who, null, strtoupper((string) Str::ulid())))->values['Código'];
    });
}

function sreErase($test, Contact $who): DataRequest
{
    ($test->in)(fn () => app(DeleteContactData::class)->handle($test->ws, $who, $test->owner->id));

    return ($test->in)(fn () => DataRequest::query()->orderByDesc('id')->firstOrFail());
}

it('al borrar a la persona, sus filas quedan vacías en la hoja y las de los demás no se tocan', function () {
    $first = sreNote($this, $this->ana, 'Cemento');
    $other = sreNote($this, $this->luis, 'Arena');
    sreNote($this, $this->ana, 'Grava');
    // Lo que el negocio escribió en su columna es del negocio.
    $this->sheets->edit($this->file, 0, function (array $rows): array {
        $rows[1][3] = 'Despachado';

        return $rows;
    });
    expect($this->sheets->read($this->file)[1])->toBe(['Ana', '+573001234567', 'Cemento', 'Despachado', $first]);

    $request = sreErase($this, $this->ana);
    $rows = $this->sheets->read($this->file);
    expect($request->status)->toBe('completed')->and($request->evidence['deleted']['sheet_rows'])->toBe(2)->and($request->getRawOriginal('erase_pending'))->toBeNull()
        ->and(array_filter($rows[1]))->toBe([3 => 'Despachado'])->and(array_filter($rows[3]))->toBe([])->and($rows[2])->toBe(['Luis', '+573007654321', 'Arena', '', $other])
        ->and(($this->in)(fn () => AgentSheetRow::query()->pluck('contact_id')->all()))->toBe([$this->luis->id]);
});

it('con Google caído, la persona se borra ya y su fila se vacía cuando vuelve', function () {
    sreNote($this, $this->ana, 'Cemento');
    $this->sheets->fail('connection', 50);
    $request = sreErase($this, $this->ana);
    expect($request->status)->toBe('erasing')->and(($this->in)(fn () => Contact::query()->withTrashed()->whereKey($this->ana->id)->exists()))->toBeFalse()
        ->and(($this->in)(fn () => AgentSheetRow::query()->count()))->toBe(0)->and(DB::table('data_requests')->value('erase_pending'))->not->toBeNull();

    $this->sheets->fail('connection', 0);
    $this->travel(20)->minutes();
    $this->artisan('igr:privacy:finish')->assertSuccessful();
    expect($request->refresh()->status)->toBe('completed')->and($request->evidence['deleted']['sheet_rows'])->toBe(1)->and(array_filter($this->sheets->read($this->file)[1]))->toBe([]);
});

it('si la hoja ya no se puede abrir, le dice al negocio qué filas borrar y no se queda esperando', function (string $why) {
    $code = sreNote($this, $this->ana, 'Cemento');
    match ($why) {
        'sin permiso' => $this->sheets->disconnect($this->ws->id), 'sin la hoja' => $this->sheets->removeFile($this->file),
        default => $this->sheets->edit($this->file, 0, fn (array $rows): array => array_replace($rows, [0 => ['Cliente', 'Celular', 'Artículo', 'Estado', 'Código de registro']])),
    };
    $request = sreErase($this, $this->ana);
    $notice = ($this->in)(fn () => Notice::query()->where('user_id', $this->owner->id)->where('kind', 'privacy.sheet_rows')->sole());
    expect($request->status)->toBe('completed')->and($request->evidence['deleted']['sheet_rows'])->toBe(0)->and($request->evidence['deleted']['sheet_rows_by_hand'])->toBe(1)
        ->and($notice->title)->toBe('Borra una fila en «Pedidos»')->and($notice->body)->toContain($code)->not->toContain('Ana')->not->toContain('3001234567');
})->with(['sin permiso', 'sin la hoja', 'cambió una columna']);

it('también lo que anotó una acción borrada, o en la hoja que usaba antes', function () {
    sreNote($this, $this->ana, 'Cemento');
    $new = $this->sheets->file('Pedidos 2027', ['Hoja 1' => []]);
    ($this->in)(fn () => app(SheetActions::class)->save($this->ws, $this->action, sreDraft($new, ['Producto' => 'field']), false, $this->owner->id));
    expect(($this->in)(fn () => SheetLink::query()->orderBy('id')->get(['subject', 'status', 'file_id'])->toArray()))->toBe([
        ['subject' => 'action_before', 'status' => 'off', 'file_id' => $this->file], ['subject' => 'action', 'status' => 'on', 'file_id' => $new]]);
    // Lo mismo en la hoja nueva no es «ya quedó anotado»: allá no está.
    sreNote($this, $this->ana, 'Cemento');
    expect($this->sheets->read($new)[1][2])->toBe('Cemento');
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/agent/actions/{$this->action->publicId()}")->assertOk();

    $request = sreErase($this, $this->ana);
    expect($request->evidence['deleted']['sheet_rows'])->toBe(2)->and(array_filter($this->sheets->read($this->file)[1]))->toBe([])->and(array_filter($this->sheets->read($new)[1]))->toBe([]);
});

it('la copia de sus datos dice qué se anotó, en cuál hoja y con qué código', function () {
    $code = sreNote($this, $this->ana, 'Cemento');
    sreNote($this, $this->luis, 'Arena');
    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->ana));
    expect($export['sheet_rows'])->toHaveCount(1)->and($export['sheet_rows'][0])->toMatchArray(['sheet' => 'Pedidos · Hoja 1', 'code' => $code]);
});
