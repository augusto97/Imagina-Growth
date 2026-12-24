<?php

use App\Domain\Services\Leads\Import\Files\OpenFile;
use App\Domain\Services\Leads\Import\Files\Sheet;
use App\Domain\Services\Leads\Import\Files\UnreadableFile;

require_once __DIR__.'/ImportFiles.php';

/* Abrir el archivo que se bajó de otro programa (0.92.0): se mira por dentro, no por el nombre. */

/** @return list<Sheet> */
function opened($test, string $content, string $name = 'negocios.csv'): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'embudo');
    file_put_contents($path, $content);
    $test->files[] = $path;
    $test->open = new OpenFile($path, $name);

    return $test->open->sheets();
}

function fileRefused($test, string $content): string
{
    try {
        opened($test, $content);
    } catch (UnreadableFile $e) {
        return $e->reason;
    }

    return 'se leyó';
}

afterEach(function () {
    ($this->open ?? null)?->close();
    array_map(unlink(...), $this->files ?? []);
});

const NEGOCIOS = [['Nombre', 'Teléfono', 'Valor', 'Nota'], ['Ana Ruiz', '3001234567', '1.250.000,50', "Quiere gris;\nmedidas 2x3"], ['Íñigo Muñoz', '3109876543', '900.000', '']];

it('lee un CSV con cualquier separador, en cualquier codificación y con saltos de línea dentro de una celda', function (string $sep, string $from, string $mark) {
    $text = $mark.($from === 'UTF-8' ? sheetCsv(NEGOCIOS, $sep) : mb_convert_encoding(sheetCsv(NEGOCIOS, $sep), $from, 'UTF-8'));
    [$sheet] = opened($this, $text);

    expect($sheet->headers)->toBe(NEGOCIOS[0])
        ->and(iterator_to_array($sheet->rows()))->toBe([2 => ['Ana Ruiz', '3001234567', '1.250.000,50', "Quiere gris;\nmedidas 2x3"], 3 => ['Íñigo Muñoz', '3109876543', '900.000']]);
})->with([
    'coma' => [',', 'UTF-8', ''], 'punto y coma con marca' => [';', 'UTF-8', "\xEF\xBB\xBF"], 'tabulador en UTF-16' => ["\t", 'UTF-16LE', "\xFF\xFE"], 'UTF-16 sin marca' => [',', 'UTF-16LE', ''],
    'UTF-16 al revés' => [';', 'UTF-16BE', "\xFE\xFF"], 'Windows' => [';', 'Windows-1252', ''], 'barra' => ['|', 'UTF-8', ''],
]);

it('devuelve a su lugar las tildes de un archivo que alguien abrió y guardó mal', function () {
    $wrong = mb_convert_encoding(sheetCsv(NEGOCIOS), 'UTF-8', 'Windows-1252');
    expect($wrong)->toContain('TelÃ©fono');

    expect(opened($this, $wrong)[0]->headers)->toBe(NEGOCIOS[0]);
});

it('salta lo que va antes de los títulos y cuenta las filas como Excel', function () {
    [$sheet] = opened($this, "sep=;\r\nReporte de ventas;;;\r\n\r\nDesde;01/01/2026;;\r\n".sheetCsv(NEGOCIOS, ';')."\r\n\r\nLuz;3005556677;;\r\n");

    expect($sheet->headers)->toBe(NEGOCIOS[0])
        ->and(array_keys(iterator_to_array($sheet->rows())))->toBe([6, 7, 10]);
});

it('le pone nombre a la columna que no tiene y distingue las repetidas', function () {
    expect(opened($this, "Teléfono,Teléfono,,teléfono\n3001234567,3109876543,algo,3201112233\n")[0]->headers)->toBe(['Teléfono', 'Teléfono (2)', 'Columna C', 'teléfono (3)']);
});

it('una hoja sin títulos no pierde su primera fila', function () {
    [$sheet] = opened($this, "Ana Ruiz,3001234567,ana@ejemplo.co\nLuis Díaz,3109876543,luis@ejemplo.co\n");

    expect($sheet->untitled)->toBeTrue()->and($sheet->headers)->toBe(['Columna A', 'Columna B', 'Columna C'])->and(count(iterator_to_array($sheet->rows())))->toBe(2);
});

it('quita la envoltura con la que otro programa protege un teléfono y deja una fórmula como texto', function () {
    [$sheet] = opened($this, "Nombre,Teléfono,Nota\nAna,\"=\"\"+573001234567\"\"\",'=1+1\nLuis,'+573109876543,\"=HYPERLINK(\"\"http://malo.example\"\")\"\n");

    expect(iterator_to_array($sheet->rows()))->toBe([2 => ['Ana', '+573001234567', '=1+1'], 3 => ['Luis', '+573109876543', '=HYPERLINK("http://malo.example")']]);
});

it('lo que un programa escribe cuando no hay nada es un vacío, no un dato', function () {
    [$sheet] = opened($this, "Nombre;Responsable;Motivo;Ciudad;Nota\nAna;N/A;-;NULL;#N/A\nNancy Null;—;None;(en blanco);nada\n");

    expect(array_values(iterator_to_array($sheet->rows())))->toBe([['Ana'], [0 => 'Nancy Null', 4 => 'nada']]);
});

it('lee todas las hojas de un Excel, con la hora de las fechas, los números enteros y su número de fila', function () {
    $sheets = opened($this, importXlsx([
        '2025' => [['Nombre', 'Teléfono', 'Valor', 'Creado'], ['Ana', 573001234567, 1250.125, ['date' => 46380.6458333]], [], ['Luis', 3109876543, 900000, ['date' => 46380]]],
        'Notas' => [['Solo esto']],
    ]), 'negocios.xlsx');

    expect(array_map(fn (Sheet $s) => $s->name, $sheets))->toBe(['2025', 'Notas'])
        ->and(iterator_to_array($sheets[0]->rows()))->toBe([2 => ['Ana', '573001234567', '1250.13', '2026-12-24 15:30:00'], 4 => ['Luis', '3109876543', '900000', '2026-12-24']]);
});

it('lee la tabla web que algunos programas llaman Excel', function () {
    $html = "<html><head><meta charset=\"utf-8\"></head><body><table><tr><th>Negocio</th><th>Cliente</th><th>Tel&eacute;fono</th></tr>\n<tr><td>Port&oacute;n</td><td>Ana&nbsp;Ruiz</td><td>+573001234567</td></tr><tr><td colspan=2>Reja<br>doble</td><td>3109876543</td></table></body></html>";
    [$sheet] = opened($this, $html, 'deals.xls');

    expect($sheet->headers)->toBe(['Negocio', 'Cliente', 'Teléfono'])
        ->and(iterator_to_array($sheet->rows()))->toBe([2 => ['Portón', 'Ana Ruiz', '+573001234567'], 3 => [0 => "Reja\ndoble", 2 => '3109876543']]);
});

it('abre un ZIP con las hojas que traiga y dice lo que no leyó', function () {
    $sheets = opened($this, importZip([
        'exportación/negocios.csv' => sheetCsv(NEGOCIOS), 'exportación/contactos.xlsx' => importXlsx(['Hoja1' => [['ID', 'Nombre'], ['1', 'Ana']]]), '../../etc/passwd' => 'x', 'leeme.pdf' => '%PDF-1.7', '__MACOSX/._negocios.csv' => 'x', 'vacia.csv' => '',
    ]), 'hubspot.zip');

    expect(array_map(fn (Sheet $s) => $s->name, $sheets))->toBe(['negocios', 'contactos'])
        ->and($this->open->unread)->toBe(['passwd', 'leeme.pdf']);
});

it('dice en palabras por qué no puede leer un archivo', function (Closure $content, string $reason) {
    expect(fileRefused($this, $content()))->toBe($reason)->and((new UnreadableFile($reason))->text())->not->toBe('');
})->with([
    'vacío' => [fn () => '', 'empty'], 'solo espacios' => [fn () => " \r\n \r\n", 'empty'], 'un PDF con otro nombre' => [fn () => '%PDF-1.7 …', 'type'], 'una foto' => [fn () => "\xFF\xD8\xFF\xE0".str_repeat("\x01\x02", 50), 'type'],
    'un Excel de los de antes' => [fn () => "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600), 'old_excel'], 'un JSON' => [fn () => '{"negocios": [1, 2]}', 'type'], 'una página web' => [fn () => '<html><body>Inicia sesión</body></html>', 'type'],
    'un ZIP sin hojas' => [fn () => importZip(['foto.jpg' => 'x']), 'zip'], 'un ZIP con clave' => [fn () => importZip(['negocios.csv' => sheetCsv(NEGOCIOS)], 'secreto'), 'zip_locked'], 'uno de LibreOffice' => [fn () => importZip(['content.xml' => '<x/>', 'mimetype' => 'x']), 'sheet'],
    'un ZIP dentro de otro' => [fn () => importZip(['dentro.csv' => importZip(['negocios.csv' => 'a,b'])]), 'zip'], 'letras sueltas' => [fn () => random_bytes(4000), 'type'],
]);
