<?php

use App\Domain\Sheets\Support\SheetSearch;
use App\Domain\Sheets\Support\SheetTable;
use App\Domain\Sheets\Support\SheetText;

/*
 * Buscar en una hoja como escribe la gente (0.90.0, docs/diseno/conexiones-abiertas.md §2.3). Lo hace el código: primero lo igual, después
 * lo que contiene todas las palabras. Nunca lo más parecido como si fuera eso: lo parecido va aparte y se pregunta.
 */

/** @return list<list<string>> */
function shsList(): array
{
    return [
        ['Producto', 'Referencia', 'Precio', 'Costo'],
        ['CEMENTOS', '', '', ''],
        ['Cemento gris 50 kg', 'C-50', '$ 32.000', '27000'],
        ['Cemento gris 25 kg', 'C-25', '$ 17.500', '15000'],
        ['Cemento blanco x 25 Kg.', 'C-26', '$ 41.000', '35000'],
        ['Cem. plástico 40kg', 'C-40', '$ 38.000', '33000'],
        ['', '', '', ''],
        ['PINTURAS', '', '', ''],
        ['Blanca galón', 'P-100', '45000', '31000'],
        ['Roja 1/4 galón', 'P-101', '18000', '12000'],
        ['Azul 2,5 galones', 'P-1234', 'Consultar', ''],
        ['', '', '', ''],
        ['FERRETERÍA', '', '', ''],
        ['Tornillo de 1/2" x 100 und', '01234', '9000', '7000'],
        ['Tornillo 1 1/2 pulgadas', '01235', '12000', '9000'],
        ['Tubo PVC 1/2', '01236', '8500', ''],
        ['Cable 3 m', '01237', '6000', ''],
        ['Metro de madera', '01238', '4000', ''],
        ['Lápiz de carpintero', '01239', '1500', ''],
        ['Puerta con vidrio', '01240', '320000', ''],
        ['Puerta sin vidrio', '01241', '250000', ''],
        ['Teja 1.000 mm', '01242', '27000', ''],
        ['Vitamina E', '01243', '20000', ''],
        ['Vitamina A', '01244', '20000', ''],
    ];
}

/**
 * Lo que encuentra: cómo coincidió y el nombre de cada fila.
 *
 * @param  list<int>  $by
 * @param  list<list<string>>|null  $rows
 * @return array{0: string, 1: list<string>, 2: int}
 */
function shsFind(string $query, array $by = [0], ?array $rows = null, int $limit = 5): array
{
    $table = SheetTable::read($rows ?? shsList());
    $found = SheetSearch::find($table, $query, $by, $limit);

    return [$found->level, array_map(fn (int $i): string => $table->items[$i]['cells'][0], $found->items), $found->total];
}

it('deja igual lo que se escribe distinto: tildes, mayúsculas, espacios, medidas, miles y fracciones', function (string $a, string $b) {
    expect(SheetText::lines([$a])[0])->toBe(SheetText::lines([$b])[0]);
})->with([
    ['CEMENTO   Gris', 'cemento gris'], ['50kg', '50 Kg.'], ['50 kilos', '50 KG'], ['1.000 mm', '1000 milímetros'], ['2,5 l', '2.50 litros'], ['½"', '1/2 pulgada'],
    ['1½ pulg', '1 1/2"'], ['AB-1234', 'ab1234'], ['3 metros cuadrados', '3 m²'], ['3m2', '3 mts 2'], ['Ñandú', 'nandu'], ['1,250.50', '1.250,5'], ['x 12 unidades', 'x12 und'],
    ['N° 8', 'número 8'], ['４０ kg', '40kg'],
]);

it('no confunde números distintos', function (string $a, string $b) {
    expect(SheetText::lines([$a])[0])->not->toBe(SheetText::lines([$b])[0]);
})->with([['1/2', '12'], ['1½', '11/2'], ['2,5', '25'], ['0,125', '125'], ['50 kg', '50 g'], ['1.5', '15']]);

it('primero lo igual y después lo que contiene todas las palabras, en el orden de la hoja', function () {
    expect(shsFind('Cemento gris 50 kg'))->toBe(['equal', ['Cemento gris 50 kg'], 1])
        ->and(shsFind('cemento gris'))->toBe(['contains', ['Cemento gris 50 kg', 'Cemento gris 25 kg'], 2])
        ->and(shsFind('Blanco cemento'))->toBe(['contains', ['Cemento blanco x 25 Kg.'], 1]);
});

it('entiende cómo escribe la gente', function (string $query, array $names) {
    [$level, $found] = shsFind($query);

    expect($found)->toBe($names)->and($level)->toBeIn(['equal', 'contains']);
})->with([
    'plurales' => ['cementos grises', ['Cemento gris 50 kg', 'Cemento gris 25 kg']],
    'plural de ces' => ['lápices', ['Lápiz de carpintero']],
    'abreviado y pegado' => ['cem. gris 50kg', ['Cemento gris 50 kg']],
    'abreviado en la hoja' => ['cemento plastico 40 kilos', ['Cem. plástico 40kg']],
    'con palabras de una pregunta' => ['¿cuánto vale el cemento gris de 25 kilos?', ['Cemento gris 25 kg']],
    'con espacios de más' => ['   cemento    blanco  ', ['Cemento blanco x 25 Kg.']],
    'una fracción' => ['tubo de 1/2', ['Tubo PVC 1/2']],
    'la medida sin decir cuál' => ['cemento gris 50', ['Cemento gris 50 kg']],
    'la medida que la hoja no dice' => ['tubo pvc 1/2 pulgada', ['Tubo PVC 1/2']],
    'uno y medio no es un medio' => ['tornillo 1 1/2', ['Tornillo 1 1/2 pulgadas']],
    'miles' => ['teja 1000 milimetros', ['Teja 1.000 mm']],
    'femenino por masculino' => ['cemento blanca', ['Cemento blanco x 25 Kg.']],
    'con vidrio no es sin vidrio' => ['puerta con vidrio', ['Puerta con vidrio']],
    'sin vidrio' => ['puerta sin vidrio', ['Puerta sin vidrio']],
    'metro es un producto y no una medida' => ['metro', ['Metro de madera']],
    'la sección dice de qué es' => ['pintura blanca', ['Blanca galón']],
    'la sección con una medida' => ['pintura roja 1/4', ['Roja 1/4 galón']],
]);

it('una letra suelta al final cuenta', function () {
    expect(shsFind('vitamina a'))->toBe(['equal', ['Vitamina A'], 1])->and(shsFind('vitamina e'))->toBe(['equal', ['Vitamina E'], 1]);
});

it('busca por la referencia aunque la escriban con otras palabras, ceros o guiones', function (string $query, string $name) {
    expect(shsFind($query, [0, 1])[1])->toBe([$name]);
})->with([
    ['ref 1234', 'Tornillo de 1/2" x 100 und'], ['referencia 01236', 'Tubo PVC 1/2'], ['código C-50', 'Cemento gris 50 kg'], ['c50', 'Cemento gris 50 kg'],
    ['P 1234', 'Azul 2,5 galones'], ['p-100', 'Blanca galón'],
]);

it('un número nunca coincide a medias', function () {
    expect(shsFind('ref 123', [0, 1]))->toBe(['none', [], 0])->and(shsFind('99999', [1]))->toBe(['none', [], 0])
        ->and(shsFind('cemento gris 5 kg')[0])->toBe('similar');
});

it('la misma cifra con otra medida no es lo mismo', function () {
    expect(shsFind('cemento gris 50 g')[0])->toBe('similar')->and(shsFind('cable 3 pulgadas')[0])->toBe('similar');
});

it('si no está, no contesta con lo parecido como si fuera eso: lo marca aparte', function (string $query, array $names) {
    [$level, $found] = shsFind($query);

    expect($level)->toBe('similar')->and($found)->toBe($names);
})->with([
    'otro color' => ['cemento verde', ['Cemento gris 50 kg', 'Cemento gris 25 kg', 'Cemento blanco x 25 Kg.']],
    'mal escrito' => ['semento gris', ['Cemento gris 50 kg', 'Cemento gris 25 kg']],
    'una letra de menos' => ['tornilo', ['Tornillo de 1/2" x 100 und', 'Tornillo 1 1/2 pulgadas']],
    'abreviado sin punto' => ['cem gris', ['Cemento gris 50 kg', 'Cemento gris 25 kg', 'Cem. plástico 40kg']],
    'una sola palabra abreviada' => ['torn.', ['Tornillo de 1/2" x 100 und', 'Tornillo 1 1/2 pulgadas']],
]);

it('lo que no se parece a nada, no se encuentra', function (string $query) {
    expect(shsFind($query))->toBe(['none', [], 0]);
})->with(['bicicleta', 'zapatos rojos talla 38', 'ladrillo']);

it('no llama igual a otra palabra que empieza igual', function () {
    $rows = [['Producto', 'Precio'], ['Salsa marina', '9000'], ['Salmón', '30000']];

    expect(shsFind('sal marina', [0], $rows)[0])->toBe('similar')->and(shsFind('sal', [0], $rows)[0])->toBe('none');
});

it('dos productos con el mismo nombre salen los dos', function () {
    $rows = [['Producto', 'Marca', 'Precio'], ['Cemento gris', 'Argos', '32000'], ['Cemento gris', 'Cemex', '31000'], ['Cemento gris 50 kg', 'Argos', '40000']];

    expect(shsFind('cemento gris', [0], $rows))->toBe(['equal', ['Cemento gris', 'Cemento gris', 'Cemento gris 50 kg'], 3]);
});

it('muestra hasta cinco y dice cuántas hay', function () {
    $rows = [['Producto', 'Precio'], ...array_map(fn (int $i): array => ["Camiseta modelo {$i}", (string) ($i * 1000)], range(1, 40))];

    expect(shsFind('camisetas', [0], $rows))->toBe(['contains', array_map(fn (int $i): string => "Camiseta modelo {$i}", range(1, 5)), 40]);
});

it('las que menos palabras de más tienen van primero', function () {
    $rows = [['Producto', 'Precio'], ['Pegante especial para cemento gris interior', '1'], ['Cemento gris 50 kg', '2'], ['Cemento gris', '3']];

    expect(shsFind('cemento gris', [0], $rows)[1])->toBe(['Cemento gris', 'Cemento gris 50 kg', 'Pegante especial para cemento gris interior']);
});

it('una fila sola que puede ser un título o un producto solo sale si no hay nada mejor', function () {
    $rows = [['Producto', 'Precio'], ['Arena', '5000'], ['', ''], ['Varillas', ''], ['Varilla 3/8', '12000'], ['', ''], ['Grava', ''], ['Cal', '900']];

    expect(shsFind('varillas', [0], $rows))->toBe(['contains', ['Varilla 3/8'], 1])->and(shsFind('grava', [0], $rows))->toBe(['equal', ['Grava'], 1]);
});

it('si la columna tiene celdas unidas, el grupo vale para las filas de abajo', function () {
    $rows = [['Categoría', 'Producto', 'Precio'], ['Cemento', 'Gris 50 kg', '32000'], ['', 'Blanco 25 kg', '41000'], ['Pintura', 'Blanca galón', '45000']];
    $table = SheetTable::read($rows);
    $found = SheetSearch::find($table, 'cemento blanco', [0, 1]);

    expect($found->level)->toBe('contains')->and(array_map(fn (int $i): string => $table->items[$i]['cells'][1], $found->items))->toBe(['Blanco 25 kg']);
});

it('el nombre escrito una sola vez vale para las filas de abajo, pero no para la del total', function () {
    $rows = [['Producto', 'Presentación', 'Precio'], ['Cemento gris', '25 kg', '17500'], ['', '50 kg', '32000'], ['Arena', 'metro cúbico', '90000'], ['', '', '139500'], ['', 'Total', '139500']];
    $table = SheetTable::read($rows);
    $prices = fn (string $q): array => array_map(fn (int $i): string => $table->items[$i]['cells'][2], SheetSearch::find($table, $q, [0])->items);

    expect($prices('cemento gris'))->toBe(['17500', '32000'])->and($prices('arena'))->toBe(['90000'])->and($table->name(1, 0))->toBe('Cemento gris')->and($table->name(3, 0))->toBe('');
});

it('pedir una sección entera trae lo que hay en ella', function () {
    expect(shsFind('pinturas'))->toBe(['contains', ['Blanca galón', 'Roja 1/4 galón', 'Azul 2,5 galones'], 3])
        // Un número no puede venir del título de la sección.
        ->and(shsFind('pinturas 5')[0])->toBe('none');
});

it('sabe cuándo no hay nada que buscar', function (string $query, bool $usable) {
    expect(SheetSearch::usable($query))->toBe($usable);
})->with([['', false], ['   ', false], ['a', false], ['¿?', false], ['precio', false], ['¿tienen?', false], ['7', true], ['cemento', true], ['c-50', true], ['te', true]]);

it('busca en cinco mil filas sin demora', function () {
    $rows = [['Producto', 'Referencia', 'Precio']];
    for ($i = 1; $i <= 5000; $i++) {
        $rows[] = ["Repuesto número {$i} para máquina industrial tipo ".chr(65 + $i % 26), 'R-'.(10000 + $i), '$ '.number_format($i * 1000, 0, ',', '.')];
    }
    $table = SheetTable::read($rows);
    $started = microtime(true);
    $found = SheetSearch::find($table, 'repuesto maquina r 14999', [0, 1]);

    expect($found->total)->toBe(1)->and($table->items[$found->items[0]]['cells'][1])->toBe('R-14999')->and(microtime(true) - $started)->toBeLessThan(1.5);
});

it('dos formas de escribir lo mismo tienen el mismo sentido; dos cosas distintas no', function () {
    foreach ([['2 bultos de Cemento gris', '2 bulto cementos GRISES'], ['Clase de inglés', 'clases ingles'], ['1/2" codo', 'codo'], ['luz led', 'luces LED'], ['50 kg de arena', 'arena 50kg']] as $i => [$a, $b]) {
        expect(SheetSearch::gist($a) === SheetSearch::gist($b))->toBe(! in_array($i, [2, 4], true));
    }
    expect(SheetSearch::gist('2 cemento 3 arena'))->not->toBe(SheetSearch::gist('3 cemento 2 arena'));
});
