<?php

use App\Domain\Services\Leads\Import\DealRow;
use App\Domain\Services\Leads\Import\Mapping;
use App\Domain\Services\Leads\Import\RowReader;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;

require_once __DIR__.'/ImportFiles.php';

/* Entender una fila del archivo de otro programa (0.92.0): el valor, la moneda, las fechas y quién es la persona. */

/** @param  array<string, string>  $fields  qué es cada columna y lo que trae */
function dealRow(array $fields, string $order = 'dmy', ?string $decimal = null, string $country = 'CO', string $written = 'COP', string $on = '2026-12-24'): DealRow
{
    $mapping = Mapping::from(array_map(fn (string $key) => explode('#', $key)[0], array_keys($fields)));
    $row = (new RowReader($mapping, array_keys($fields), $order, 'America/Bogota', $written, $country, $decimal))->deal(7, array_filter(array_values($fields), fn (string $cell) => $cell !== ''));
    $row->in('COP', app(ExchangeRates::class), CarbonImmutable::parse($on));

    return $row;
}

it('entiende una venta completa', function () {
    $row = dealRow(['title' => 'Portón  de  hierro', 'stage' => 'Cotizado', 'value' => '$ 1.250.000,50', 'created' => '2/11/2026', 'updated' => '02.11.2026 16:30:00', 'closed' => '20/11/2026', 'next_step_at' => '30/12/2026',
        'contact_name' => 'Ana María Ruiz', 'phone' => '300 123 4567', 'email' => ' ANA@Ejemplo.co ', 'note' => 'Rojo', 'note#2' => 'Norte'], decimal: ',');

    expect($row)->line->toBe(7)->title->toBe('Portón de hierro')->stage->toBe('Cotizado')->value->toBe('1250000.50')->original->toBeNull()->problems->toBe([])
        ->and($row->created?->toIso8601String())->toBe('2026-11-02T17:00:00+00:00')->and($row->updated?->toIso8601String())->toBe('2026-11-02T21:30:00+00:00')
        ->and($row->nextAt?->toIso8601String())->toBe('2026-12-30T14:00:00+00:00') // 9 a. m. en Bogotá
        ->and($row->extra)->toBe([['note', 'Rojo'], ['note#2', 'Norte']])
        ->and($row->person)->first->toBe('Ana')->last->toBe('María Ruiz')->phones->toBe(['+573001234567'])->emails->toBe(['ana@ejemplo.co']);
});

it('saca a la persona de donde venga escrita', function (array $fields, ?string $first, ?string $last, array $emails = []) {
    $person = dealRow($fields)->person;

    expect([$person->first, $person->last, $person->emails])->toBe([$first, $last, $emails]);
})->with([
    'con su correo al lado' => [['contact_name' => 'Ana Ruiz (ana@ejemplo.co)'], 'Ana', 'Ruiz', ['ana@ejemplo.co']],
    'apellido, nombre' => [['contact_name' => 'Ruiz Peña, Ana'], 'Ana', 'Ruiz Peña'],
    'en dos columnas' => [['first_name' => 'Ana María', 'last_name' => 'Ruiz'], 'Ana María', 'Ruiz'],
    'nombre completo y apellido aparte' => [['contact_name' => 'Ana', 'last_name' => 'Ruiz'], 'Ana', 'Ruiz'],
    'sin nombre, con empresa' => [['contact_name' => 'Sin nombre', 'company' => 'Casa Ruiz'], 'Casa Ruiz', null],
    'un número no es un nombre' => [['contact_name' => '3001234567'], null, null],
    'Lead #123 tampoco' => [['contact_name' => 'Lead #123'], null, null],
    'una empresa con coma' => [['contact_name' => 'Ruiz & Hijos, S.A.S.'], 'Ruiz', '& Hijos, S.A.S.'],
]);

it('de varias personas en una celda, la primera es la suya y las demás se anotan', function () {
    $person = dealRow(['contact_name' => 'Ana Ruiz (ana@ejemplo.co); Luis Díaz (luis@ejemplo.co)', 'contact_id' => '501;502'])->person;

    expect($person)->first->toBe('Ana')->emails->toBe(['ana@ejemplo.co'])->others->toBe(['Luis Díaz (luis@ejemplo.co)'])->ids->toBe(['501', '502']);
});

it('saca los teléfonos de una celda, primero el celular', function (string $cell, array $phones, string $country = 'CO') {
    expect(dealRow(['phone' => $cell], country: $country)->person->phones)->toBe($phones);
})->with([
    'fijo y celular' => ['606 880 1234 / 300 123 4567', ['+573001234567', '+576068801234']],
    'dos con indicativo, sin nada en medio' => ['+573001234567 +573109876543', ['+573001234567', '+573109876543']],
    'con «y»' => ['3001234567 y 3109876543', ['+573001234567', '+573109876543']],
    'el mismo con y sin indicativo' => ["300 123 4567\n+57 300 123 4567", ['+573001234567']],
    'de Excel' => ['573001234567.0', ['+573001234567']],
    'de México' => ['55 1234 5678', ['+525512345678'], 'MX'],
    'con texto' => ['cel: 3001234567', ['+573001234567']],
]);

it('dice qué no entendió, sin perder la fila', function (array $fields, string $problem) {
    expect(implode(' ', dealRow($fields)->problems))->toContain($problem);
})->with([
    'un teléfono dañado por Excel' => [['phone' => '5,73E+11'], 'Excel le borró números'],
    'un teléfono imposible' => [['phone' => '12345'], 'El teléfono no es válido.'],
    'un correo a medias' => [['email' => 'ana@ejemplo'], 'El correo no es válido.'],
    'un valor en palabras con números' => [['value' => 'entre 3 y 5 millones'], 'No entendimos el valor'],
    'un valor negativo' => [['value' => '-500000'], 'El valor es negativo'],
    'un número enorme' => [['value' => '573001234567890'], 'demasiado grande'],
    'una fecha imposible' => [['created' => '45/13/2026'], 'No entendimos la fecha de creación.'],
    'un país que no existe' => [['country' => 'Narnia'], 'No reconocimos el país.'],
]);

it('un vacío escrito no es un problema', function () {
    $row = dealRow(['created' => '0000-00-00 00:00:00', 'closed' => '-', 'won_at' => 'N/A', 'value' => '-', 'phone' => 'no tiene', 'updated' => 'nunca']);

    expect([$row->problems, $row->created, $row->value])->toBe([[], null, null]);
});

it('cero es sin valor', function () {
    expect(dealRow(['value' => '0.00'])->value)->toBeNull()->and(dealRow(['value' => '0.00'])->problems)->toBe([]);
});

it('pasa a la moneda del negocio lo que venía en otra, con la tasa de ese día, y guarda lo que decía', function () {
    importRates(['2026-11-01' => 4000, '2026-12-20' => 4200]);

    $one = fn (array $fields, string $on = '2026-11-02', string $written = 'COP') => [($row = dealRow($fields, written: $written, on: $on))->value, $row->original, $row->problems];
    expect($one(['value' => '99.90', 'currency' => 'US Dollar']))->toBe(['399600.00', 'USD 99,9', []])
        ->and($one(['value' => 'US$ 100'], '2026-12-24'))->toBe(['420000.00', 'USD 100', []])
        ->and($one(['value' => '100'], written: 'USD'))->toBe(['400000.00', 'USD 100', []])
        ->and($one(['value' => '100000', 'currency' => 'Peso colombiano']))->toBe(['100000.00', null, []]);
});

it('«$» y «pesos» son la moneda del archivo; la que venga escrita junto al valor manda', function () {
    importRates(['2026-11-01' => 4000]);
    $one = fn (string $value, string $currency = '') => [($row = dealRow(['value' => $value, 'currency' => $currency], on: '2026-11-02'))->value, $row->original, count($row->problems)];

    expect($one('100', '$'))->toBe(['100.00', null, 0])->and($one('100', 'Pesos'))->toBe(['100.00', null, 0])->and($one('100', 'Doblones'))->toBe(['100.00', null, 1])
        ->and($one('COP$500.000'))->toBe(['500000.00', null, 0])->and($one('500 dólares'))->toBe(['2000000.00', 'USD 500', 0])->and($one('USD500', '$'))->toBe(['2000000.00', 'USD 500', 0])
        ->and($one('Bs. 38.453'))->toBe([null, 'VES 38.453', 1])->and($one('38453 bolívares'))->toBe([null, 'VES 38.453', 1])->and($one('38.453', 'Bs'))->toBe([null, 'VES 38.453', 1])->and($one('S/ 120'))->toBe([null, 'PEN 120', 1]);
});

it('sin la tasa de ese día, el valor queda escrito en la nota y no se inventa', function () {
    importRates(['2026-11-01' => 4000]);
    $old = dealRow(['value' => '100', 'currency' => 'USD'], on: '2023-05-10');

    expect([$old->value, $old->original])->toBe([null, 'USD 100'])->and($old->problems)->toHaveCount(1);
});

it('con el mes primero, lee la fecha al revés', function () {
    expect(dealRow(['created' => '11/02/2026 09:15:00 am'], order: 'mdy')->created?->toIso8601String())->toBe('2026-11-02T14:15:00+00:00');
});
