<?php

use App\Domain\Sheets\Support\SheetTable;

/*
 * Una lista de precios de verdad (0.90.0, docs/diseno/conexiones-abiertas.md §2.3): los títulos no siempre están arriba, hay celdas
 * unidas, secciones, filas vacías, títulos repetidos y columnas sin título. De todo eso sale una tabla que el agente puede leer.
 */

/**
 * @param  list<list<string>>  $rows
 * @param  list<array{title: string, n: int}>  $needed
 */
function shtRead(array $rows, ?int $header = null, array $needed = []): SheetTable
{
    return SheetTable::read($rows, $header, $needed);
}

/** Lo que se busca de cada fila: su primera celda. @return list<string> */
function shtFirst(SheetTable $table): array
{
    return array_map(fn (array $i): string => $i['cells'][0], $table->items);
}

it('encuentra los títulos en la fila 1 o más abajo, debajo del nombre del negocio, la fecha y las filas vacías', function (array $above) {
    $table = shtRead([...$above, ['Producto', 'Referencia', 'Precio'], ['Cemento gris 50 kg', 'C-50', '$ 32.000'], ['Varilla 1/2"', 'V-12', '$ 24.500']]);

    expect($table->header)->toBe(count($above))
        ->and(array_column($table->columns, 'title'))->toBe(['Producto', 'Referencia', 'Precio'])
        ->and(shtFirst($table))->toBe(['Cemento gris 50 kg', 'Varilla 1/2"'])
        ->and($table->titled)->toBeTrue();
})->with([
    'en la primera' => [[]],
    'con la primera vacía' => [[['', '', '']]],
    'con el nombre del negocio' => [[['FERRETERÍA LA 14', '', ''], ['', '', '']]],
    'con el nombre y la fecha' => [[['Lista de precios', '', '12/12/2026']]],
    'con tres renglones encima' => [[['LISTA DE PRECIOS', '', ''], ['Vigente desde el 1 de diciembre', '', ''], ['', '', '']]],
]);

it('si la persona dice en qué fila están los títulos, esa es', function () {
    $rows = [['Producto', 'Precio'], ['Nombre', 'Valor'], ['Cemento', '32000']];

    expect(shtRead($rows, 1)->header)->toBe(1)->and(array_column(shtRead($rows, 1)->columns, 'title'))->toBe(['Nombre', 'Valor']);
});

it('una hoja sin títulos lo dice: la primera fila ya es un producto', function () {
    $table = shtRead([['Cemento gris', '$ 32.000'], ['Cemento blanco', '$ 41.000']]);

    expect($table->titled)->toBeFalse();
});

it('una hoja vacía no tiene columnas ni filas', function (array $rows) {
    $table = shtRead($rows);

    expect($table->columns)->toBe([])->and($table->items)->toBe([])->and($table->isEmpty())->toBeTrue();
})->with(['sin nada' => [[]], 'con filas en blanco' => [[['', ''], ['', '']]]]);

it('dos columnas con el mismo título se distinguen por su letra, y una sin título se puede ver pero no elegir', function () {
    $table = shtRead([['Producto', 'Precio', '', 'Precio'], ['Cemento', '32000', 'Bodega 2', '30000']]);

    expect(array_map(fn (array $c): array => [$c['title'], $c['n'], $c['letter'], $c['of'], $c['filled']], $table->columns))->toBe([
        ['Producto', 1, 'A', 1, 1], ['Precio', 1, 'B', 2, 1], ['', 1, 'C', 1, 1], ['Precio', 2, 'D', 2, 1],
    ])->and($table->column('Precio', 2))->toBe(3)->and($table->column('precio', 1))->toBe(1)->and($table->column('Costo', 1))->toBeNull();
});

it('una columna vacía y sin título no aparece', function () {
    expect(array_column(shtRead([['Producto', '', 'Precio', ''], ['Cemento', '', '32000', '']])->columns, 'letter'))->toBe(['A', 'C']);
});

it('si alguien pone filas encima o cambia el orden de las columnas, las encuentra por su título', function () {
    $needed = [['title' => 'Producto', 'n' => 1, 'of' => 1], ['title' => 'Precio', 'n' => 1, 'of' => 1]];
    $moved = shtRead([['Actualizada hoy', '', ''], ['PRECIO ', 'Notas', 'producto'], ['$ 32.000', '', 'Cemento']], 0, $needed);

    expect($moved->header)->toBe(1)->and($moved->place($needed))->toBe(['at' => [2, 0], 'problem' => null, 'title' => '']);
});

it('si cambió el título de una columna, dice cuál falta', function () {
    $needed = [['title' => 'Producto', 'n' => 1, 'of' => 1], ['title' => 'Precio', 'n' => 1, 'of' => 1]];
    $table = shtRead([['Producto', 'Precio 2026', 'Costo'], ['Cemento', '32000', '30000']], 0, $needed);

    expect($table->header)->toBe(0)->and($table->place($needed))->toBe(['at' => [], 'problem' => 'column', 'title' => 'Precio']);
});

it('si ahora hay más o menos columnas con ese título, no adivina cuál era: podría ser la que se dejó por fuera', function (array $titles, int $n, int $of) {
    $needed = [['title' => 'Precio', 'n' => $n, 'of' => $of]];

    expect(shtRead([$titles, ['Cemento', '32000', '30000', '1']], 0, $needed)->place($needed))->toBe(['at' => [], 'problem' => 'repeated', 'title' => 'Precio']);
})->with([
    'pusieron otra' => [['Producto', 'Precio', 'Precio', 'Notas'], 1, 1], 'quitaron una' => [['Producto', 'Precio', 'Costo', 'Notas'], 2, 2],
    'pusieron una en medio' => [['Producto', 'Precio', 'Precio', 'Precio'], 2, 2],
]);

it('no toma una sección, una fila vacía ni los títulos repetidos como un producto', function () {
    $table = shtRead([
        ['Producto', 'Referencia', 'Precio'],
        ['CEMENTOS', '', ''],
        ['Gris 50 kg', 'C-50', '$ 32.000'],
        ['Blanco 25 kg', 'C-25', '$ 41.000'],
        ['', '', ''],
        ['PINTURAS', '', ''],
        ['Producto', 'Referencia', 'Precio'],
        ['Blanca galón', 'P-1', 'Consultar'],
        ['Roja galón', 'P-2', ''],
    ]);

    expect(shtFirst($table))->toBe(['Gris 50 kg', 'Blanco 25 kg', 'Blanca galón', 'Roja galón'])
        ->and(array_map(fn (array $i): ?string => $i['section']['text'] ?? null, $table->items))->toBe(['CEMENTOS', 'CEMENTOS', 'PINTURAS', 'PINTURAS'])
        ->and(array_column($table->items, 'row'))->toBe([2, 3, 7, 8]);
});

it('un producto sin precio sigue siendo un producto, aunque esté después de una fila vacía', function () {
    $table = shtRead([
        ['Producto', 'Precio'],
        ['Cemento gris', ''],
        ['Cemento blanco', '41000'],
        ['', ''],
        ['Varilla 1/2', ''],
        ['Varilla 3/8', '12000'],
    ]);

    expect(shtFirst($table))->toBe(['Cemento gris', 'Cemento blanco', 'Varilla 1/2', 'Varilla 3/8'])
        // Puede ser un producto o el título de lo que sigue: queda dicho, para mostrarlo solo si no hay nada mejor.
        ->and(array_column($table->items, 'maybe'))->toBe([false, false, true, false]);
});

it('un producto al que le falta todo lo demás no se confunde con una sección aunque otra columna tenga textos más largos', function () {
    $table = shtRead([
        ['Producto', 'Descripción', 'Precio'],
        ['Arena', '', ''],
        ['Cemento gris', 'Para placas, columnas y todo tipo de obra', '32000'],
        ['Cemento blanco', 'Para acabados finos, juntas y enchapes', '41000'],
    ]);

    expect(shtFirst($table))->toBe(['Arena', 'Cemento gris', 'Cemento blanco']);
});

it('una sección escrita en otra columna también se reconoce', function () {
    $table = shtRead([
        ['Código', 'Producto', 'Precio'],
        ['Cementos', '', ''],
        ['C-50', 'Gris 50 kg', '32000'],
        ['C-25', 'Blanco 25 kg', '41000'],
        ['', 'Pinturas', ''],
        ['P-1', 'Blanca', '50000'],
    ]);

    expect($table->items[0]['section'])->toBe(['text' => 'Cementos', 'column' => 0])->and($table->items)->toHaveCount(4);
});

it('limpia lo que no se lee: espacios de más, saltos de línea y las fallas de una fórmula', function () {
    $table = shtRead([["  Producto\n", 'Precio'], ["Cemento\n gris\u{00A0} 50 kg ", '#N/A'], ['Arena', '#¡REF!'], ['Grava', '#REF!'], ['Cal', '#DIV/0!'], ['Yeso', '#1']]);

    expect($table->columns[0]['title'])->toBe('Producto')->and($table->items[0]['cells'])->toBe(['Cemento gris 50 kg', ''])
        ->and(array_map(fn (array $i): string => $i['cells'][1], $table->items))->toBe(['', '', '', '', '#1']);
});

it('cuenta las celdas vacías de cada columna, para avisar de las celdas unidas', function () {
    $table = shtRead([['Producto', 'Precio'], ['Cemento 25', '32000'], ['Cemento 50', ''], ['Cemento 75', '']]);

    expect($table->columns[1]['filled'])->toBe(1)->and(count($table->items))->toBe(3);
});

it('no se toma los datos como títulos aunque todo sea texto', function () {
    $table = shtRead([['Nombre', 'Ciudad', 'Asesor'], ['Ana', 'Cali', 'Luis'], ['Marta', 'Bogotá', 'Luis']]);

    expect($table->header)->toBe(0)->and($table->titled)->toBeTrue()->and($table->items)->toHaveCount(2);
});
