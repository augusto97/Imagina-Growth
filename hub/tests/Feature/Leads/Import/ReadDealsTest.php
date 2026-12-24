<?php

use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Import\Files\UnreadableFile;
use App\Domain\Services\Leads\Import\ReadFile;
use App\Domain\Services\Leads\Import\SheetFacts;
use App\Domain\Services\Leads\Models\LeadImport;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';

/* Encontrar los negocios y los contactos dentro de lo que se subió, juntar las hojas iguales y guardar sus filas (0.92.0). */

beforeEach(function () {
    leadsSetUp($this);
    Storage::fake('local');
});

/** @param  array<string, string>  $files  nombre → contenido */
function readImport($test, array $files): LeadImport
{
    $paths = [];
    foreach ($files as $name => $content) {
        $paths[] = ['path' => importUpload($content, $name)->getPathname(), 'name' => $name];
    }

    return leadsRun($test, function () use ($test, $files, $paths) {
        $import = LeadImport::query()->create(['workspace_id' => $test->ws->id, 'source' => 'other', 'filename' => (string) array_key_first($files), 'file_hash' => str_repeat('a', 64)]);
        app(ReadFile::class)->handle($import, $paths, $test->ws);
        $import->save();

        return $import->fresh();
    });
}

/** @return array<int, array<int, string>> */
function storedRows($test, LeadImport $import, string $kind = 'deals', int $after = 0): array
{
    return leadsRun($test, fn () => iterator_to_array(StoredRows::read($import, $kind, sheetOf($import, $kind)->parts, $after)));
}

function sheetOf(LeadImport $import, string $kind = 'deals'): SheetFacts
{
    return SheetFacts::from($import->facts[$kind]) ?? throw new RuntimeException('sin hoja');
}

it('guarda las filas cifradas y sigue desde donde se le diga', function () {
    [$titles, $rows] = importSample('excel');
    $import = readImport($this, ['clientes.csv' => importCsv([$titles, ...$rows], ';')]);
    $sheet = sheetOf($import);

    expect($sheet->rows)->toBe(3)->and($sheet->headers())->toBe($titles)->and($sheet->columns[0])->toBe(['name' => 'Nombre', 'filled' => 3, 'examples' => ['Ana Ruiz', 'Luis Díaz', 'Marta León']])
        ->and(array_combine($titles, $sheet->guess)['Celular'])->toBe('phone')
        ->and(array_keys(storedRows($this, $import)))->toBe([2, 3, 4])->and(array_keys(storedRows($this, $import, after: 3)))->toBe([4])
        ->and($import->facts['people'])->toBeNull();
    $files = Storage::disk('local')->allFiles();
    expect($files)->toHaveCount(1)->and($files[0])->toStartWith("imports/{$this->ws->id}/embudo-")->and(Storage::disk('local')->get($files[0]))->not->toContain('Ana');
});

it('de un ZIP con varias hojas, sabe cuál es la de los negocios y cuál la de los contactos', function () {
    [$titles, $rows] = importSample('hubspot');
    $import = readImport($this, ['hubspot.zip' => importZip([
        'contactos.csv' => importCsv([['Record ID', 'First Name', 'Last Name', 'Email', 'Phone Number'], ['501', 'Ana', 'Ruiz', 'ana@ejemplo.co', '+573001234567']]),
        'empresas.csv' => importCsv([['Record ID', 'Company name', 'Company Domain Name'], ['7', 'Casa Ruiz', 'ejemplo.co']]),
        'negocios.csv' => importCsv([$titles, ...$rows]), 'leeme.pdf' => '%PDF-1.7',
    ])]);

    expect(sheetOf($import)->name)->toBe('negocios')->and(sheetOf($import, 'people'))->name->toBe('contactos')->guess->toBe(['contact_id', 'first_name', 'last_name', 'email', 'phone'])
        ->and($import->facts['unread'])->toBe(['leeme.pdf'])->and($import->facts['other_sheets'])->toBe(['empresas'])
        ->and(storedRows($this, $import, 'people'))->toBe([2 => ['501', 'Ana', 'Ruiz', 'ana@ejemplo.co', '+573001234567']]);
});

it('recibe los contactos en un segundo archivo', function () {
    [$titles, $rows] = importSample('clientify');
    $import = readImport($this, ['oportunidades.csv' => importCsv([$titles, ...$rows]), 'contactos.csv' => importCsv([['Nombre', 'Apellidos', 'Teléfono', 'Etapa', 'Valor'], ['Ana', 'Ruiz', '3001234567', 'Cliente', '10']])]);

    expect(sheetOf($import)->name)->toBe('oportunidades.csv')->and(sheetOf($import, 'people')->name)->toBe('contactos.csv');
});

it('junta las hojas con los mismos títulos, aunque cambien de orden, y usa su nombre como etapa si no hay otra', function () {
    $import = readImport($this, ['ventas.xlsx' => importXlsx([
        'Cotizados' => [['Cliente', 'Teléfono', 'Valor', 'Producto'], ['Ana Ruiz', '3001234567', 100, 'Reja'], ['Luis Díaz', '3109876543', 200, 'Portón']],
        'Vendidos' => [['Teléfono', 'Cliente', 'Producto', 'Valor'], ['3201112233', 'Marta León', 'Reja', 300]],
        'Precios' => [['Producto', 'Precio'], ['Reja', 100]],
    ])]);
    $sheet = sheetOf($import);

    expect($sheet->headers())->toBe(['Cliente', 'Teléfono', 'Valor', 'Producto', 'Hoja'])->and($sheet->guess[4])->toBe('stage')->and($sheet->rows)->toBe(3)
        ->and(storedRows($this, $import))->toEqual([2 => ['Ana Ruiz', '3001234567', '100', 'Reja', 'Cotizados'], 3 => ['Luis Díaz', '3109876543', '200', 'Portón', 'Cotizados'], 5 => ['Marta León', '3201112233', '300', 'Reja', 'Vendidos']])
        ->and([$sheet->place(3), $sheet->place(5)])->toBe(['Cotizados · 3', 'Vendidos · 2'])
        ->and($import->facts['other_sheets'])->toBe(['Precios']);
});

it('si las hojas ya dicen la etapa, su nombre no se usa', function () {
    $import = readImport($this, ['ventas.xlsx' => importXlsx([
        '2025' => [['Cliente', 'Teléfono', 'Etapa'], ['Ana Ruiz', '3001234567', 'Cotizado']], '2026' => [['Cliente', 'Teléfono', 'Etapa'], ['Luis Díaz', '3109876543', 'Vendido']],
    ])]);

    expect(sheetOf($import)->guess)->toBe(['contact_name', 'phone', 'stage', 'ignore'])->and(sheetOf($import)->rows)->toBe(2);
});

it('un archivo que no trae ventas dice qué le falta', function (string $content, string $reason) {
    try {
        readImport($this, ['algo.csv' => $content]);
    } catch (UnreadableFile $e) {
        expect($e->reason)->toBe($reason);

        return;
    }
    $this->fail('se leyó');
})->with(['solo los títulos' => ["Nombre,Teléfono,Etapa\n", 'headers'], 'una sola columna' => ["Teléfono\n3001234567\n3109876543\n", 'one_column'], 'dos columnas y una vacía' => ["Nombre,Teléfono\nAna,\nLuis,\n", 'one_column'], 'nada' => ["\n\n", 'empty']]);

it('con más filas que el tope, trae las primeras y lo dice', function () {
    $import = readImport($this, ['muchas.csv' => "Nombre,Celular,Etapa\n".implode('', array_map(fn (int $i) => "Persona $i,300".(1000000 + $i).",Nuevo\n", range(1, ReadFile::MAX_ROWS + 5)))]);

    expect(sheetOf($import))->rows->toBe(ReadFile::MAX_ROWS)->truncated->toBeTrue()->parts->toHaveCount(100);
})->skip(fn () => getenv('IMPORT_BIG') !== '1', 'Con IMPORT_BIG=1: 100.000 filas');
