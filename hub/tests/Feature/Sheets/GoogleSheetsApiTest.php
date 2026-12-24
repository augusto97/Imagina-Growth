<?php

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetCell;
use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Data\SheetColumn;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Google\GoogleSheetsApi;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Support\SheetsSetup;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Connections\Support\ConnectionFixtures;

/*
 * El cliente de Google Sheets (0.90.0, docs/diseno/conexiones-abiertas.md §2), contra respuestas con la forma de la documentación oficial
 * (https://developers.google.com/workspace/sheets/api/reference/rest). No hay cuenta real: todo va con Http::fake.
 */
uses(ConnectionFixtures::class);

const SHEET = '1BxiMVs0XRA5nFMdKvBdBZjgmUUqptlbs74OgvE2upms';

beforeEach(function () {
    $this->setUpConnections();
    $this->sent = [];
    /** @var array<string, callable> lo que contesta cada llamada, por «MÉTODO ruta» */
    $this->answers = [];
    $this->oauth = app(CurrentWorkspace::class)->run($this->ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $this->ws->id, 'provider' => ConnectionProvider::Google, 'subject' => SheetsConnection::SUBJECT, 'status' => 'active', 'account_name' => 'tienda@gmail.com',
        'scopes' => [SheetsConnection::SCOPE], 'credentials' => ['access_token' => 'ya29.uno', 'refresh_token' => 'rt'], 'expires_at' => now()->addHour(),
    ]));
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.dos', 'expires_in' => 3599, 'scope' => SheetsConnection::SCOPE]),
        'sheets.googleapis.com/*' => function (Request $r) {
            $path = substr((string) parse_url($r->url(), PHP_URL_PATH), strlen('/v4/spreadsheets'));
            $this->sent[] = (object) ['key' => $r->method().' '.$path, 'body' => json_decode($r->body(), true), 'token' => $r->header('Authorization')[0] ?? '', 'url' => $r->url()];
            $answer = $this->answers[$r->method().' '.$path] ?? null;

            return $answer === null ? Http::response(['error' => ['code' => 500, 'message' => 'sin respuesta: '.$path]], 500) : $answer($r);
        },
    ]);
    $this->book = fn (array $tabs = [[0, 'Clientes', 1000, 26]], string $title = 'Mis clientes') => Http::response(['spreadsheetId' => SHEET, 'spreadsheetUrl' => 'https://docs.google.com/spreadsheets/d/'.SHEET.'/edit', 'properties' => ['title' => $title],
        // Un cero no viene escrito: así contesta Google el número de la primera pestaña.
        'sheets' => array_map(fn (array $t): array => ['properties' => array_filter(['sheetId' => $t[0], 'title' => $t[1], 'sheetType' => $t[4] ?? 'GRID', 'hidden' => $t[5] ?? false, 'gridProperties' => ['rowCount' => $t[2], 'columnCount' => $t[3]]], fn ($v) => $v !== 0 && $v !== false)], $tabs)]);
    $this->google = fn (int $status, string $state, string $reason = '') => Http::response(['error' => ['code' => $status, 'message' => 'x', 'status' => $state,
        'details' => $reason === '' ? [] : [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $reason, 'domain' => 'googleapis.com']]]], $status);
    $this->api = app(SheetsApi::class);
    expect($this->api)->toBeInstanceOf(GoogleSheetsApi::class);
    $this->fails = function (callable $do): SheetsError {
        try {
            $do();
        } catch (SheetsError $e) {
            return $e;
        }
        throw new RuntimeException('No falló.');
    };
});

it('crea una hoja con su pestaña, los títulos en negrita, la fila fija y el formato de cada columna', function () {
    $this->answers = ['POST ' => fn () => ($this->book)([[0, 'Interesados', 1000, 26]], 'Tienda · Interesados'), 'POST /'.SHEET.':batchUpdate' => fn () => Http::response(['spreadsheetId' => SHEET])];
    $file = $this->api->create($this->ws->id, "Tienda ·  Interesados\n", 'Interesados', [new SheetColumn('Fecha', 'datetime'), new SheetColumn('Nombre'), new SheetColumn('Cuánto', 'money'), new SheetColumn('Cita', 'date')]);

    expect($file->id)->toBe(SHEET)->and($file->name)->toBe('Tienda · Interesados')->and($file->url)->toContain('docs.google.com')
        ->and($file->tabs[0]->id)->toBe(0)->and($file->tabs[0]->name)->toBe('Interesados')
        ->and($this->sent)->toHaveCount(2)->and($this->sent[0]->token)->toBe('Bearer ya29.uno');
    $body = $this->sent[0]->body;
    expect($body['properties'])->toBe(['title' => 'Tienda · Interesados', 'locale' => 'es_CO', 'timeZone' => 'America/Bogota'])
        ->and($body['sheets'][0]['properties'])->toBe(['title' => 'Interesados', 'gridProperties' => ['rowCount' => 1000, 'columnCount' => 26, 'frozenRowCount' => 1]])
        ->and($body['sheets'][0]['data'][0]['rowData'][0]['values'][1])->toBe(['userEnteredValue' => ['stringValue' => 'Nombre'], 'userEnteredFormat' => ['textFormat' => ['bold' => true]]]);
    $formats = array_map(fn (array $r): array => [$r['repeatCell']['range']['startColumnIndex'], $r['repeatCell']['range']['startRowIndex'], $r['repeatCell']['cell']['userEnteredFormat']['numberFormat']], $this->sent[1]->body['requests']);
    expect($formats)->toBe([[0, 1, ['type' => 'DATE_TIME', 'pattern' => 'dd/mm/yyyy hh:mm']], [2, 1, ['type' => 'NUMBER', 'pattern' => '#,##0']], [3, 1, ['type' => 'DATE', 'pattern' => 'dd/mm/yyyy']]]);
});

it('si Google no tiene el español de ese país, la crea sin él', function () {
    $this->answers = ['POST ' => fn (Request $r) => isset(json_decode($r->body(), true)['properties']['locale']) ? ($this->google)(400, 'INVALID_ARGUMENT') : ($this->book)()];
    expect($this->api->create($this->ws->id, 'Mis clientes', 'Clientes', [new SheetColumn('Nombre')])->name)->toBe('Mis clientes')->and($this->sent)->toHaveCount(2);
});

it('si Google no deja crear la hoja no habla de una que no existe', function () {
    $this->answers = ['POST ' => fn () => ($this->google)(403, 'PERMISSION_DENIED')];
    $error = ($this->fails)(fn () => $this->api->create($this->ws->id, 'Mis clientes', 'Clientes', [new SheetColumn('Nombre')]));
    expect($error->reason)->toBe('forbidden')->and($error->forPerson())->toContain('crear la hoja')->not->toContain('esa hoja');
});

it('una hoja que ya quedó creada no se pierde porque falle el formato', function () {
    $this->answers = ['POST ' => fn () => ($this->book)()];
    expect($this->api->create($this->ws->id, 'Mis clientes', 'Clientes', [new SheetColumn('Fecha', 'date')])->id)->toBe(SHEET);
});

it('abre una: dice cómo se llama ahora y sus pestañas con celdas que se ven', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)([[0, 'Lista', 40, 6], [77, 'Gráfico', 0, 0, 'OBJECT'], [88, 'Vieja', 10, 3, 'GRID', true], [99, 'Precios', 12, 4]])];
    $file = $this->api->open($this->ws->id, SHEET);
    expect(array_map(fn ($t) => [$t->id, $t->name, $t->rows, $t->columns], $file->tabs))->toBe([[0, 'Lista', 40, 6], [99, 'Precios', 12, 4]])
        ->and($file->tab(99)?->name)->toBe('Precios')->and($file->tab(77))->toBeNull()
        // La que está oculta no se ofrece para elegir, pero sigue ahí: lo que ya se guardaba en ella no se da por perdido.
        ->and($file->tab(88)?->name)->toBe('Vieja')
        ->and($this->sent[0]->url)->toContain('fields=');
});

it('agrega una pestaña con otro nombre si ya hay una igual, en una sola llamada', function () {
    // También cuenta la que está oculta: para Google el nombre ya está usado.
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)([[0, 'interesados', 40, 6], [9, 'Interesados 2', 40, 6, 'GRID', true]]), 'POST /'.SHEET.':batchUpdate' => fn () => Http::response(['spreadsheetId' => SHEET])];
    $tab = $this->api->addTab($this->ws->id, SHEET, 'Interesados', [new SheetColumn('Código'), new SheetColumn('Valor', 'money', 2)]);
    $requests = $this->sent[1]->body['requests'];
    expect($tab->name)->toBe('Interesados 3')->and($requests)->toHaveCount(3)
        ->and($requests[0]['addSheet']['properties']['sheetId'])->toBe($tab->id)->and($requests[0]['addSheet']['properties']['gridProperties']['frozenRowCount'])->toBe(1)
        ->and($requests[1]['updateCells']['start'])->toBe(['sheetId' => $tab->id, 'rowIndex' => 0, 'columnIndex' => 0])
        ->and($requests[2]['repeatCell']['cell']['userEnteredFormat']['numberFormat']['pattern'])->toBe('#,##0.00');
});

it('una pestaña con muchas columnas nace con sitio de sobra, y una que ya se usa recibe las nuevas con su título y su formato', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)(), 'POST /'.SHEET.':batchUpdate' => fn () => Http::response(['spreadsheetId' => SHEET])];
    $many = array_map(fn (int $n) => new SheetColumn('Pregunta '.$n), range(1, 30));
    $this->api->addTab($this->ws->id, SHEET, 'Respuestas', $many);
    expect($this->sent[1]->body['requests'][0]['addSheet']['properties']['gridProperties']['columnCount'])->toBe(40);

    $this->sent = [];
    $this->api->addColumns($this->ws->id, SHEET, 0, 2, 7, [new SheetColumn('Ciudad'), new SheetColumn('Ganado el', 'date')]);
    expect($this->sent)->toHaveCount(1);
    [$titles, $format] = $this->sent[0]->body['requests'];
    expect($titles['updateCells']['start'])->toBe(['sheetId' => 0, 'rowIndex' => 2, 'columnIndex' => 7])
        ->and(array_column(array_column($titles['updateCells']['rows'][0]['values'], 'userEnteredValue'), 'stringValue'))->toBe(['Ciudad', 'Ganado el'])
        ->and($format['repeatCell']['range'])->toBe(['sheetId' => 0, 'startRowIndex' => 3, 'startColumnIndex' => 8, 'endColumnIndex' => 9]);
    $this->api->addColumns($this->ws->id, SHEET, 0, 0, 7, []);
    expect($this->sent)->toHaveCount(1);

    // La pestaña ya no está: se dice eso y no «Google no aceptó los datos».
    $this->answers['POST /'.SHEET.':batchUpdate'] = fn () => ($this->google)(400, 'INVALID_ARGUMENT');
    expect(($this->fails)(fn () => $this->api->addColumns($this->ws->id, SHEET, 77, 0, 7, [new SheetColumn('Ciudad')]))->reason)->toBe('tab');
});

it('lee las filas como se ven, todas del mismo ancho, sin pedir más de lo que tiene la pestaña', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)([[0, 'Lista', 40, 3]]), 'POST /'.SHEET.'/values:batchGetByDataFilter' => fn () => Http::response(['valueRanges' => [['valueRange' => ['range' => 'Lista!A1:C40', 'majorDimension' => 'ROWS',
        'values' => [['Producto', 'Precio', 'Nota'], ['Cemento gris', '$ 32.000'], [], ['Arena', '$ 9.000', 'por bulto']]], 'dataFilters' => [['gridRange' => ['endRowIndex' => 40, 'endColumnIndex' => 3]]]]]])];
    expect($this->api->rows($this->ws->id, SHEET, 0, 2000, 30))->toBe([['Producto', 'Precio', 'Nota'], ['Cemento gris', '$ 32.000', ''], ['', '', ''], ['Arena', '$ 9.000', 'por bulto']])
        ->and($this->sent[1]->body)->toBe(['dataFilters' => [['gridRange' => ['sheetId' => 0, 'startRowIndex' => 0, 'endRowIndex' => 40, 'startColumnIndex' => 0, 'endColumnIndex' => 3]]], 'majorDimension' => 'ROWS', 'valueRenderOption' => 'FORMATTED_VALUE']);
});

it('una pestaña vacía no tiene filas', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)(), 'POST /'.SHEET.'/values:batchGetByDataFilter' => fn () => Http::response(['valueRanges' => [['valueRange' => ['majorDimension' => 'ROWS']]]])];
    expect($this->api->rows($this->ws->id, SHEET, 0, 10, 5))->toBe([]);
});

it('lee columnas sueltas aunque Google las devuelva en otro orden y con el cero sin escribir', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)([[0, 'Ventas', 100, 8]]), 'POST /'.SHEET.'/values:batchGetByDataFilter' => fn () => Http::response(['valueRanges' => [
        ['valueRange' => ['majorDimension' => 'COLUMNS', 'values' => [['Código', 'ig_1', '', 'ig_3']]], 'dataFilters' => [['gridRange' => ['startColumnIndex' => 7, 'endColumnIndex' => 8, 'endRowIndex' => 100]]]],
        ['valueRange' => ['majorDimension' => 'COLUMNS', 'values' => [['Fecha', '24/12/2026']]], 'dataFilters' => [['gridRange' => ['endColumnIndex' => 1, 'endRowIndex' => 100]]]],
    ]])];
    // La 40 no existe en la hoja: vuelve vacía, del mismo largo que las demás.
    expect($this->api->columns($this->ws->id, SHEET, 0, [0, 7, 40], 50_000))->toBe([0 => ['Fecha', '24/12/2026', '', ''], 7 => ['Código', 'ig_1', '', 'ig_3'], 40 => ['', '', '', '']])
        ->and($this->sent[1]->body['dataFilters'])->toHaveCount(2)->and($this->sent[1]->body['majorDimension'])->toBe('COLUMNS');
});

it('ve los títulos y la columna del código en una sola lectura, venga como venga cada rango', function () {
    $this->answers = ['POST /'.SHEET.'/values:batchGetByDataFilter' => fn () => Http::response(['valueRanges' => [
        ['valueRange' => ['majorDimension' => 'ROWS', 'values' => [['ld_10'], [], ['ld_12']]], 'dataFilters' => [['gridRange' => ['sheetId' => 7, 'startRowIndex' => 3, 'startColumnIndex' => 1, 'endColumnIndex' => 2]]]],
        ['valueRange' => ['majorDimension' => 'ROWS', 'values' => [['Mis clientes'], ['Nota', 'Código', 'Nombre'], ['llamar', 'ld_1', 'Ana']]], 'dataFilters' => [['gridRange' => ['sheetId' => 7, 'endRowIndex' => 3]]]],
    ]])];
    $seen = $this->api->glance($this->ws->id, SHEET, 7, 3, 1);
    expect($seen->head)->toBe([['Mis clientes'], ['Nota', 'Código', 'Nombre'], ['llamar', 'ld_1', 'Ana']])
        ->and($seen->column)->toBe([1 => 'Código', 2 => 'ld_1', 3 => 'ld_10', 5 => 'ld_12'])
        ->and($this->sent)->toHaveCount(1)
        ->and($this->sent[0]->body['dataFilters'])->toBe([['gridRange' => ['sheetId' => 7, 'startRowIndex' => 0, 'endRowIndex' => 3]], ['gridRange' => ['sheetId' => 7, 'startRowIndex' => 3, 'startColumnIndex' => 1, 'endColumnIndex' => 2]]]);
    // Para agregar filas basta con los títulos.
    $this->api->glance($this->ws->id, SHEET, 7, 10);
    expect($this->sent[1]->body['dataFilters'])->toHaveCount(1);
});

it('una pestaña más corta que lo que se pidió se vuelve a pedir recortada, y una que ya no está lo dice', function () {
    $this->answers = [
        'POST /'.SHEET.'/values:batchGetByDataFilter' => fn (Request $r) => (json_decode($r->body(), true)['dataFilters'][0]['gridRange']['endRowIndex'] ?? 0) > 4 ? ($this->google)(400, 'INVALID_ARGUMENT')
            : Http::response(['valueRanges' => [['valueRange' => ['values' => [['Código'], ['ld_1']]], 'dataFilters' => [['gridRange' => ['endRowIndex' => 4]]]]]]),
        'GET /'.SHEET => fn () => ($this->book)([[0, 'Lista', 4, 3]]),
    ];
    expect($this->api->glance($this->ws->id, SHEET, 0, 10, 0)->column)->toBe([0 => 'Código', 1 => 'ld_1']);
    expect(($this->fails)(fn () => $this->api->glance($this->ws->id, SHEET, 55, 10, 0))->reason)->toBe('tab');
});

it('con el formato de cada columna, hasta la celda que hoy queda vacía sabe cómo se va a ver', function () {
    $this->answers = ['POST /'.SHEET.':batchUpdate' => fn () => Http::response(['spreadsheetId' => SHEET])];
    $this->api->change($this->ws->id, SHEET, 0, new SheetChanges([], [['ld_1', 45.5, null, null]], true, [0 => new SheetColumn('Código'), 1 => new SheetColumn('Valor', 'money', 2), 3 => new SheetColumn('Ganado el', 'date')]));
    expect($this->sent[0]->body['requests'][0]['appendCells'])->toBe(['sheetId' => 0, 'rows' => [['values' => [
        ['userEnteredValue' => ['stringValue' => 'ld_1']],
        ['userEnteredValue' => ['numberValue' => 45.5], 'userEnteredFormat' => ['numberFormat' => ['type' => 'NUMBER', 'pattern' => '#,##0.00']]],
        [],
        ['userEnteredFormat' => ['numberFormat' => ['type' => 'DATE', 'pattern' => 'dd/mm/yyyy']]],
    ]]], 'fields' => 'userEnteredValue,userEnteredFormat.numberFormat']);
});

it('corrige celdas y agrega filas en una sola llamada, sin volver fórmula un texto', function () {
    $this->answers = ['POST /'.SHEET.':batchUpdate' => fn () => Http::response(['spreadsheetId' => SHEET])];
    $at = CarbonImmutable::parse('2026-12-24 15:30', 'America/Bogota');
    $this->api->change($this->ws->id, SHEET, 99, new SheetChanges(
        [new SheetCell(4, 3, 'Pagado'), new SheetCell(4, 2, 45000), new SheetCell(2, 5, null), new SheetCell(4, 6, true)],
        [['=IMPORTXML("http://malo")', '+57 300 123 4567', 12.5, SheetDate::day($at), SheetDate::time($at), null]],
    ));

    expect($this->sent)->toHaveCount(1);
    $requests = $this->sent[0]->body['requests'];
    // La 4 lleva dos celdas seguidas juntas y la otra aparte; borrar una celda es mandarla vacía.
    expect($requests[0])->toBe(['updateCells' => ['start' => ['sheetId' => 99, 'rowIndex' => 2, 'columnIndex' => 5], 'rows' => [['values' => [[]]]], 'fields' => 'userEnteredValue']])
        ->and($requests[1]['updateCells']['start'])->toBe(['sheetId' => 99, 'rowIndex' => 4, 'columnIndex' => 2])
        ->and($requests[1]['updateCells']['rows'][0]['values'])->toBe([['userEnteredValue' => ['numberValue' => 45000]], ['userEnteredValue' => ['stringValue' => 'Pagado']]])
        ->and($requests[2]['updateCells']['rows'][0]['values'])->toBe([['userEnteredValue' => ['boolValue' => true]]])
        ->and($requests[3]['appendCells']['fields'])->toBe('userEnteredValue')
        ->and($requests[3]['appendCells']['rows'][0]['values'])->toBe([['userEnteredValue' => ['stringValue' => '=IMPORTXML("http://malo")']], ['userEnteredValue' => ['stringValue' => '+57 300 123 4567']],
            ['userEnteredValue' => ['numberValue' => 12.5]], ['userEnteredValue' => ['numberValue' => 46380]], ['userEnteredValue' => ['numberValue' => 46380.64583333]], []]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'batchUpdate') && str_contains($r->body(), '"values":[{}]') && ! str_contains($r->body(), 'formulaValue'));

    // En una hoja de la persona cada fila lleva cómo se ve.
    $this->api->change($this->ws->id, SHEET, 99, new SheetChanges(rows: [[SheetDate::day($at), 3, 2.5, 'x']], styled: true));
    $row = $this->sent[1]->body['requests'][0]['appendCells'];
    expect($row['fields'])->toBe('userEnteredValue,userEnteredFormat.numberFormat')
        ->and(array_map(fn (array $c) => $c['userEnteredFormat']['numberFormat']['pattern'] ?? null, $row['rows'][0]['values']))->toBe(['dd/mm/yyyy', '#,##0', '#,##0.00', null]);
    // Sin nada que cambiar no llama.
    $this->api->change($this->ws->id, SHEET, 99, new SheetChanges);
    expect($this->sent)->toHaveCount(2);
});

it('dice por qué no se pudo y si hace falta que alguien haga algo', function (int $status, string $state, string $reason, string $expected, bool $someone) {
    $this->answers = ['GET /'.SHEET => fn () => ($this->google)($status, $state, $reason)];
    $e = ($this->fails)(fn () => $this->api->open($this->ws->id, SHEET));
    expect($e->reason)->toBe($expected)->and($e->needsSomeone())->toBe($someone)->and($e->getMessage())->not->toBe('');
})->with([
    'borrada o sin permiso de verla' => [404, 'NOT_FOUND', '', 'gone', true],
    'la cuenta no puede con ella' => [403, 'PERMISSION_DENIED', '', 'forbidden', true],
    'la API apagada en Google Cloud' => [403, 'PERMISSION_DENIED', 'SERVICE_DISABLED', 'setup', true],
    'el permiso no alcanza' => [403, 'PERMISSION_DENIED', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'auth', true],
    'demasiadas' => [429, 'RESOURCE_EXHAUSTED', 'RATE_LIMIT_EXCEEDED', 'busy', false],
    'no le gustó' => [400, 'INVALID_ARGUMENT', '', 'rejected', false],
    'se cayó' => [503, 'UNAVAILABLE', '', 'connection', false],
]);

it('recuerda que falta activar la API para decírselo a la plataforma, y lo olvida con la primera llamada que sale bien', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->google)(403, 'PERMISSION_DENIED', 'SERVICE_DISABLED')];
    ($this->fails)(fn () => $this->api->open($this->ws->id, SHEET));
    expect(SheetsSetup::isMissing())->toBeTrue();
    // Otra falla no dice nada de la API.
    $this->answers = ['GET /'.SHEET => fn () => ($this->google)(404, 'NOT_FOUND')];
    ($this->fails)(fn () => $this->api->open($this->ws->id, SHEET));
    expect(SheetsSetup::isMissing())->toBeTrue();
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)()];
    $this->api->open($this->ws->id, SHEET);
    expect(SheetsSetup::isMissing())->toBeFalse();
});

it('cada motivo tiene su texto', function () {
    $texts = array_map(SheetsError::text(...), SheetsError::REASONS);
    expect(array_unique($texts))->toHaveCount(count(SheetsError::REASONS));
});

it('espera lo que diga Google', function () {
    $this->answers = ['GET /'.SHEET => fn () => Http::response([], 429, ['Retry-After' => '7'])];
    expect(($this->fails)(fn () => $this->api->open($this->ws->id, SHEET))->retryAfter)->toBe(7);
});

it('si no contesta, lo dice sin tumbar nada', function () {
    $this->answers = ['GET /'.SHEET => function () {
        throw new ConnectionException('cURL error 28');
    }];
    expect(($this->fails)(fn () => $this->api->open($this->ws->id, SHEET))->reason)->toBe('connection');
});

it('un permiso que Google ya no acepta se renueva una vez; si no se puede, la conexión queda vencida', function () {
    $this->answers = ['GET /'.SHEET => fn (Request $r) => $r->hasHeader('Authorization', 'Bearer ya29.dos') ? ($this->book)() : ($this->google)(401, 'UNAUTHENTICATED')];
    expect($this->api->open($this->ws->id, SHEET)->name)->toBe('Mis clientes')->and(array_column($this->sent, 'token'))->toBe(['Bearer ya29.uno', 'Bearer ya29.dos'])
        ->and($this->oauth->fresh()->secret('access_token'))->toBe('ya29.dos');

    $this->refake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400), 'sheets.googleapis.com/*' => ($this->google)(401, 'UNAUTHENTICATED'), '*' => Http::response([])]);
    expect(($this->fails)(fn () => $this->api->open($this->ws->id, SHEET))->reason)->toBe('auth')
        ->and($this->oauth->fresh()->status)->toBe('expired')->and($this->api->connected($this->ws->id))->toBeFalse();
    // Y ya no llama más.
    expect(($this->fails)(fn () => $this->api->rows($this->ws->id, SHEET, 0, 5, 5))->reason)->toBe('auth');
});

it('una pestaña que quitaron se dice como tal, también al escribir', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)([[0, 'Lista', 40, 6]]), 'POST /'.SHEET.':batchUpdate' => fn () => ($this->google)(400, 'INVALID_ARGUMENT')];
    expect(($this->fails)(fn () => $this->api->rows($this->ws->id, SHEET, 99, 5, 5))->reason)->toBe('tab')
        ->and(($this->fails)(fn () => $this->api->change($this->ws->id, SHEET, 99, new SheetChanges(rows: [['x']])))->reason)->toBe('tab')
        // La pestaña está: lo que no le gustó fue otra cosa.
        ->and(($this->fails)(fn () => $this->api->change($this->ws->id, SHEET, 0, new SheetChanges(rows: [['x']])))->reason)->toBe('rejected');
});

it('sin una cuenta conectada, o con un id con otra forma, no llama', function () {
    expect(($this->fails)(fn () => $this->api->open($this->ws->id, '../../otro?x='))->reason)->toBe('gone');
    $this->oauth->forceFill(['scopes' => ['openid']])->save();
    expect($this->api->connected($this->ws->id))->toBeFalse()->and(($this->fails)(fn () => $this->api->open($this->ws->id, SHEET))->reason)->toBe('auth');
    $this->oauth->forceFill(['scopes' => [SheetsConnection::SCOPE], 'status' => 'revoked'])->save();
    expect($this->api->connected($this->ws->id))->toBeFalse()->and(SheetsConnection::of($this->ws->id))->toBeNull()->and($this->sent)->toBe([]);
    // La cuenta de los anuncios no es la de las hojas, aunque tenga el mismo permiso.
    $this->oauth->forceFill(['status' => 'active', 'subject' => ''])->save();
    expect($this->api->connected($this->ws->id))->toBeFalse();
});

it('lo que corre solo deja sitio para lo que alguien está esperando, y ninguno pasa del tope de Google', function () {
    $this->answers = ['GET /'.SHEET => fn () => ($this->book)(), 'POST /'.SHEET.':batchUpdate' => fn () => Http::response([])];
    $row = new SheetChanges(rows: [['x']]);
    for ($i = 0; $i < 44; $i++) {
        $this->api->change($this->ws->id, SHEET, 0, $row);
    }
    // 55 por minuto en una cuenta: solo, hasta 44; con alguien esperando, los demás.
    $e = ($this->fails)(fn () => $this->api->change($this->ws->id, SHEET, 0, $row));
    expect($e->reason)->toBe('busy')->and($e->retryAfter)->toBeGreaterThan(0)->and($e->retryAfter)->toBeLessThanOrEqual(60);
    for ($i = 0; $i < 11; $i++) {
        $this->api->change($this->ws->id, SHEET, 0, $row, waiting: true);
    }
    expect(($this->fails)(fn () => $this->api->change($this->ws->id, SHEET, 0, $row, waiting: true))->reason)->toBe('busy')->and($this->sent)->toHaveCount(55);
    // Leer va por otra cuenta, y al minuto siguiente se puede otra vez.
    expect($this->api->open($this->ws->id, SHEET)->id)->toBe(SHEET);
    $this->travel(61)->seconds();
    $this->api->change($this->ws->id, SHEET, 0, $row);
    expect($this->sent)->toHaveCount(57);
});

it('los días y las horas se guardan como los guarda una hoja, en la hora del negocio', function () {
    // Los ejemplos de la documentación: el 1 de enero de 1900 es 2 y el mediodía, medio día.
    expect(SheetDate::day(CarbonImmutable::parse('1900-01-01'))->serial())->toBe(2.0)
        ->and(SheetDate::time(CarbonImmutable::parse('1900-02-01 15:00'))->serial())->toBe(33.625)
        ->and(SheetDate::time(CarbonImmutable::parse('2026-12-24 20:30', 'UTC')->setTimezone('America/Bogota'))->text())->toBe('2026-12-24 15:30');
});
