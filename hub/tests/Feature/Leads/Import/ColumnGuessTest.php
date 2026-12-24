<?php

use App\Domain\Services\Leads\Import\Amounts;
use App\Domain\Services\Leads\Import\ColumnFacts;
use App\Domain\Services\Leads\Import\ColumnGuess;
use App\Domain\Services\Leads\Import\DateOrder;
use App\Domain\Services\Leads\Import\Moments;
use App\Domain\Services\Leads\Import\Outcomes;

require_once __DIR__.'/ImportFiles.php';

/* Reconocer lo que trae un archivo de otro programa (0.92.0): qué es cada columna, cada valor, cada fecha y cada estado. */

/**
 * @param  list<string>  $headers
 * @param  list<list<string>>  $rows
 * @return array<string, string>
 */
function guessed(array $headers, array $rows, string $kind = 'deals'): array
{
    $facts = array_map(fn () => new ColumnFacts('CO'), $headers);
    foreach ($rows as $row) {
        foreach ($row as $i => $cell) {
            $cell === '' ? null : $facts[$i]->see($cell);
        }
    }

    return array_combine($headers, ColumnGuess::for($headers, $facts, $kind));
}

it('reconoce las columnas de cada programa', function (string $from) {
    [$headers, $rows, $expected] = importSample($from);

    expect(guessed($headers, $rows))->toBe($expected);
})->with(['kommo', 'hubspot', 'pipedrive', 'pipedrive-pt', 'zoho', 'bitrix24', 'clientify', 'excel']);

it('reconoce una fecha aunque el título venga al revés y casi todas digan que sigue abierta', function () {
    $open = fn (string $name) => [$name, '3001234567', 'Nuevo', '24.12.2026 10:00:00', 'not closed', '24.12.2026 10:00:00', 'sin fecha', ''];
    $columns = guessed(['Main contact', 'Work phone (contact)', 'Stage', 'Date Created', 'Date closed', 'Date modified', 'Date won', 'Opened on'],
        [$open('Ana'), $open('Luis'), $open('Marta'), ['Pedro', '3101234567', 'Won', '01.11.2026 10:00:00', '20.11.2026 10:00:00', '20.11.2026 10:00:00', 'sin fecha', '01.11.2026']]);

    expect($columns)->toMatchArray(['Main contact' => 'contact_name', 'Date Created' => 'created', 'Date closed' => 'closed', 'Date modified' => 'updated'])
        // La que dice que es una fecha y no trae ninguna no llena las notas de «sin fecha».
        ->and($columns['Date won'])->toBe('ignore');
});

it('en el archivo de contactos el ID, el nombre y el teléfono son de la persona', function () {
    $columns = guessed(['ID de registro', 'Nombre', 'Apellidos', 'Correo', 'Número de teléfono', 'Propietario del contacto', 'Nombre de la empresa', 'Ciudad', 'Estado del lead', 'Creado por'],
        [['501', 'Ana', 'Ruiz', 'ana@ejemplo.co', '+573001234567', 'Paola', 'Casa Ruiz', 'Manizales', 'Nuevo', 'Paola']], 'people');

    expect($columns)->toMatchArray(['ID de registro' => 'contact_id', 'Nombre' => 'first_name', 'Apellidos' => 'last_name', 'Correo' => 'email', 'Número de teléfono' => 'phone', 'Nombre de la empresa' => 'company', 'Ciudad' => 'city', 'Creado por' => 'ignore'])
        ->and(array_intersect(['stage', 'owner', 'status', 'title'], $columns))->toBe([]);
});

it('no confunde el departamento con la etapa, ni el teléfono de la empresa o del asesor con el de la persona', function () {
    $columns = guessed(['Cliente', 'Teléfono', 'Teléfono de la empresa', 'Correo del asesor', 'Estado'], [['Ana', '3001234567', '6011112233', 'paola@negocio.co', 'Jalisco'], ['Luis', '3109876543', '6011112233', 'paola@negocio.co', 'Puebla']]);

    expect($columns)->toMatchArray(['Cliente' => 'contact_name', 'Teléfono' => 'phone', 'Teléfono de la empresa' => 'note', 'Correo del asesor' => 'note', 'Estado' => 'note']);
});

it('le cree a lo que trae la columna, no solo a su título', function () {
    $columns = guessed(['Nombre', 'Teléfono', 'Valor', 'Fecha de creación', 'Correo'], [['Ana', 'no tiene', 'por definir', 'ayer', 'pendiente'], ['Luis', 'pedir', 'alto', 'hace un mes', 'no usa']]);

    expect(array_intersect(['phone', 'value', 'created', 'email'], $columns))->toBe([]);
});

it('reconoce una hoja hecha a mano, con los títulos que le puso cada quien', function () {
    $row = fn (string $want, string $stage): array => ['27/10/2026', 'Génesis Colmenares', '300 321 6932', $want, '262,50', '$', 'Carlos', $stage, 'Caro', 'Llega el viernes'];
    expect(guessed(['Fecha', 'Cliente', 'Tlf', 'Qué quiere', 'Precio en dólares', 'Moneda', 'Vendedor', 'Estado', 'Por qué no compró', 'Observaciones'], [$row('Correa de tiempo', 'Preguntó'), $row('Bomba de agua', 'Cotizado')]))->toBe([
        'Fecha' => 'created', 'Cliente' => 'contact_name', 'Tlf' => 'phone', 'Qué quiere' => 'service', 'Precio en dólares' => 'value', 'Moneda' => 'currency', 'Vendedor' => 'owner', 'Estado' => 'stage', 'Por qué no compró' => 'lost_reason',
        'Observaciones' => 'notes',
    ]);
    foreach (['Necesidad', 'Qué busca', 'Qué necesita', 'Solicitud', 'Requerimiento', 'Interés', 'Qué le interesa', 'Qué pidió'] as $title) {
        expect(guessed([$title, 'Celular'], [['Correa de tiempo', '3003216932'], ['Bomba de agua', '3109876543']])[$title])->toBe('service', $title);
    }
});

it('el teléfono y el correo se reconocen por lo que traen, aunque el título no los nombre', function () {
    $rows = [['Ana Ruiz', '300 123 4567', 'ana@correo.co', '1032456789', '3001112233'], ['Luis Díaz', '+57 310 987 6543', 'luis@correo.co', '52123456', '3001112233']];
    expect(guessed(['Nombre', 'Contacto', 'Dirección electrónica', 'Cédula', 'Número del vendedor'], $rows))->toBe(['Nombre' => 'contact_name', 'Contacto' => 'phone', 'Dirección electrónica' => 'email', 'Cédula' => 'note', 'Número del vendedor' => 'note'])
        ->and(guessed(['Nombre', 'Factura', 'WhatsApp'], [['Ana', '3001234567', '3109876543'], ['Luis', '3001234568', '3109876544']]))->toBe(['Nombre' => 'contact_name', 'Factura' => 'note', 'WhatsApp' => 'phone']);
});

it('entiende un valor como lo escriba cada quien', function (string $raw, ?string $value) {
    expect(Amounts::parse($raw))->toBe($value);
})->with([
    ['$1.250.000,00', '1250000.00'], ['1,250,000.00', '1250000.00'], ["1'250.000", '1250000.00'], ["$ 1'250.000,50", '1250000.50'], ['1.2M', '1200000.00'], ['1,5 millones', '1500000.00'], ['800 mil', '800000.00'],
    ['R$ 1.250,00', '1250.00'], ['(1,250.00)', '-1250.00'], ['-500', '-500.00'], ['1.250.000,-', '1250000.00'], ['COP 1.250.000', '1250000.00'], ['1.250.000 mxn', '1250000.00'], ['1250000.0', '1250000.00'], ['1.250', '1250.00'],
    ['12,5', '12.50'], ['1 250 000', '1250000.00'], ['US$ 99.90', '99.90'], ['0', '0.00'], ['1.250.00', '1250.00'], ['N/A', null], ['—', null], ['por definir', null], ['24/12/2026', null], ['50%', null], ['entre 1 y 2 millones', null],
]);

it('un punto solo es de miles, salvo que la columna muestre que con él separa los decimales', function () {
    expect(Amounts::style(['99.90', '1250.5', '1.250']))->toBe('.')
        ->and(Amounts::parse('1.250', '.'))->toBe('1.25')
        ->and(Amounts::style(['1.250.000', '350.000']))->toBe(',')
        ->and(Amounts::style(['1.250', '350']))->toBeNull();
});

it('entiende una fecha como la escriba cada programa', function (string $raw, ?string $utc) {
    expect(Moments::parse($raw, 'dmy', 'America/Bogota')['at'] ?? null)?->format('Y-m-d H:i')->toBe($utc);
})->with([
    ['2026-12-24', '2026-12-24 17:00'], ['2026-12-24 15:30', '2026-12-24 20:30'], ['2026-12-24T15:30:00Z', '2026-12-24 15:30'], ['2026/12/24 15:30 GMT-5', '2026-12-24 20:30'], ['24.12.2026 15:30:12', '2026-12-24 20:30'],
    ['12/24/2026 3:30 PM', '2026-12-24 20:30'], ['24/12/2026, 3:30 p. m.', '2026-12-24 20:30'], ['24/12/26', '2026-12-24 17:00'], ['24 de diciembre de 2026', '2026-12-24 17:00'], ['Dec 24, 2026 3:30 PM', '2026-12-24 20:30'],
    ['24 de dez. de 2026', '2026-12-24 17:00'], ['46380.6458333', '2026-12-24 20:30'], ['1798126200000', '2026-12-24 15:30'], ['20261224', '2026-12-24 17:00'], ['03/04/2026', '2026-04-03 17:00'],
]);

it('no inventa una fecha', function (string $raw) {
    expect(Moments::parse($raw, 'dmy', 'America/Bogota'))->toBeNull();
})->with(['0000-00-00', '-', 'N/A', '2026-02-30', 'mañana', '3001234567', 'Etapa 3', '1250000']);

it('decide si primero va el día o el mes con todo el archivo, y si no se sabe lo pregunta', function () {
    $order = function (array $past, array $other = [], string $today = '2026-12-24'): DateOrder {
        $order = new DateOrder($today);
        array_map(fn (string $raw) => $order->see($raw, true), $past);
        array_map(fn (string $raw) => $order->see($raw, false), $other);

        return $order;
    };

    expect($order(['03/04/2026', '24/12/2026'])->answer())->toBe('dmy')
        ->and($order(['03/04/2026', '12/24/2026 10:00'])->answer())->toBe('mdy')
        ->and($order(['2026-04-03', '3 abr 2026'])->answer())->toBe('dmy')
        // Creado el 5 de diciembre no puede ser si hoy es 24 de mayo: es el 12 de mayo.
        ->and($order(['05/12/2026'], [], '2026-05-24')->answer())->toBe('mdy')
        ->and($order(['03/04/2026 10:30', '05/06/2026'])->answer())->toBeNull()
        ->and($order(['03/04/2026 10:30', '05/06/2026'])->example)->toBe('03/04/2026');
});

it('sabe si una etapa dice que se ganó, se perdió o sigue abierta', function (string $text, ?string $kind) {
    expect(Outcomes::of($text))->toBe($kind);
})->with([
    ['Closed Won', 'won'], ['Logrado con éxito', 'won'], ['Cierre ganado', 'won'], ['Ganho', 'won'], ['Vendido', 'won'], ['Cerrado y no realizado', 'lost'], ['Closed Lost to Competition', 'lost'], ['Venta Perdido', 'lost'], ['No vendido', 'lost'],
    ['No interesado', 'lost'], ['Abierto', 'open'], ['En curso', 'open'], ['Propuesta', null], ['Pendiente por pagado', null], ['Seguimiento a cliente', null], ['', null],
]);
