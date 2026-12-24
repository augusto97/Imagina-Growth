<?php

use App\Domain\Contacts\Support\XlsxReader;
use App\Support\Xlsx;
use Carbon\CarbonImmutable;

/*
 * Una tabla en Excel (0.91.0): lo que escribió alguien nunca se lee como una fórmula, y las fechas son fechas. Se lee con el lector que ya usa la
 * importación de contactos.
 */

function xlsxOf(array $columns, array $rows, array $above = [], string $color = '#1F2937'): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'prueba');
    try {
        $count = Xlsx::write($path, "Casos: [mayo/junio] de 'Café'", $columns, $rows, $above, $color);
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $book = (string) $zip->getFromName('xl/workbook.xml');
        $styles = (string) $zip->getFromName('xl/styles.xml');
        $zip->close();

        return ['count' => $count, 'rows' => XlsxReader::rows($path), 'xml' => $xml, 'book' => $book, 'styles' => $styles];
    } finally {
        @unlink($path);
    }
}

it('un texto que empieza como una fórmula queda como texto, y nada de lo que alguien escribió daña el archivo', function () {
    $nasty = ['=HYPERLINK("https://malo.test","Premio")', '+57 300 123 4567', '-1', '@todos', "Dos\nrenglones & <b>negrita</b> \"comillas\"", "con\x07 campana y 😀", '_x0041_', '007'];
    $file = xlsxOf([['label' => 'Texto', 'width' => 40], ['label' => 'N', 'type' => 'number']], array_map(fn (string $v, int $i): array => [$v, $i], $nasty, array_keys($nasty)));
    expect($file['count'])->toBe(8)->and($file['xml'])->not->toContain('<f>')
        ->and(array_column($file['rows'], 0))->toBe(['Texto', '=HYPERLINK("https://malo.test","Premio")', '+57 300 123 4567', '-1', '@todos', "Dos\nrenglones & <b>negrita</b> \"comillas\"", 'con campana y 😀', '_x005F_x0041_', '007'])
        ->and(simplexml_load_string($file['xml']))->not->toBeFalse()
        // El formato de texto: ni al editar la celda se vuelve una fórmula.
        ->and($file['styles'])->toContain('numFmtId="49"');
});

it('las fechas y los números se pueden ordenar, y lo que falta queda vacío', function () {
    $file = xlsxOf([['label' => 'Entró', 'type' => 'datetime'], ['label' => 'Vence', 'type' => 'date'], ['label' => 'Días', 'type' => 'number'], ['label' => 'A tiempo']], [
        [CarbonImmutable::parse('2026-12-24 15:15', 'America/Bogota'), CarbonImmutable::parse('2027-01-19', 'America/Bogota'), 15, true], [null, null, null, false],
    ], ['Casos de Café Sierra', 'Todos.']);
    // 24 de diciembre a las 3:15 p. m.: 46380 días desde el origen de Excel, y 0,6354166667 de día.
    expect($file['xml'])->toContain('<v>46380.6354166667</v>')->toContain('<v>46406</v>')->toContain('<v>15</v>')
        ->and($file['rows'])->toBe([[0 => 'Casos de Café Sierra'], [0 => 'Todos.'], [0 => 'Entró', 1 => 'Vence', 2 => 'Días', 3 => 'A tiempo'], [0 => '2026-12-24', 1 => '2027-01-19', 2 => '15', 3 => 'Sí'], [3 => 'No']])
        ->and($file['xml'])->toContain('<pane ySplit="4"')->toContain('<autoFilter ref="A4:D6"/>')->and($file['book'])->toContain("'Casos   mayo junio  de  Café'!\$A\$4:\$D\$6");
});

it('el encabezado se lee sobre el color de la marca, también si es claro', function () {
    $head = fn (string $color): string => preg_match('/<b\/><sz val="11"\/><color rgb="FF([0-9A-F]{6})"/', xlsxOf([['label' => 'A']], [], [], $color)['styles'], $m) === 1 ? $m[1] : '';
    expect($head('#0F766E'))->toBe('FFFFFF')->and($head('#FACC15'))->toBe('111827')->and($head('raro'))->toBe('FFFFFF');
});
