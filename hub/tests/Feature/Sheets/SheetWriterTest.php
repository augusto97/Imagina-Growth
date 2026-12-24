<?php

use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Data\SheetCell;
use App\Domain\Sheets\Exports\ExportProblems;
use App\Domain\Sheets\Exports\ExportQueue;
use App\Domain\Sheets\Exports\SheetWriter;
use App\Domain\Sheets\Models\SheetRow;
use App\Domain\Sheets\Support\SheetsError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Sheets\Support\SheetsWorld;

/*
 * «Guardar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): una fila por registro que se corrige sola, sin perder ni repetir
 * nada y sin tocar lo que la persona agregó.
 */

uses(SheetsWorld::class);

beforeEach(fn () => $this->setUpSheets());

it('guarda cada cliente interesado en una fila, con el código primero y las palabras de la app', function () {
    $lead = $this->lead(['owner_id' => $this->owner->id, 'value_ws' => 1250000]);
    $link = $this->write($this->keep(days: 30));

    expect($this->sheet($link)[0])->toBe(['Código', 'Llegó el', 'Nombre', 'Teléfono', 'Correo', 'Etapa', 'Valor', 'Responsable', 'De dónde llegó'])
        ->and($this->lines($link))->toBe([[
            'Código' => $lead->publicId(), 'Llegó el' => '10/02/2027 10:00', 'Nombre' => 'Ana María Gómez', 'Teléfono' => '+573001112233', 'Correo' => 'ana@example.com', 'Etapa' => 'Nuevo',
            'Valor' => '1250000', 'Responsable' => 'Laura Dueña', 'De dónde llegó' => 'WhatsApp',
        ]])
        ->and($link->file_name)->toBe('Pinturas La 14 · Clientes interesados')->and($link->tab_name)->toBe('Clientes interesados');
    // La cola sabe de quién es la fila y su huella, nada más.
    $row = (array) DB::table('sheet_rows')->first();
    expect($row)->toMatchArray(['state' => 'written', 'pending' => 0, 'contact_id' => $lead->contact_id])->and(json_encode($row))->not->toContain('Ana')->not->toContain('300111');
});

it('sin nada nuevo no llama a Google, y diez cambios en un minuto son una sola corrección', function () {
    $lead = $this->lead();
    $link = $this->write($this->keep(days: 30));
    $this->sheets->calls = [];
    $this->write($link);
    expect($this->sheets->calls)->toBe([]);

    foreach (['quoted', 'new', 'quoted'] as $stage) {
        $this->changed($lead, ['stage' => $stage]);
    }
    $this->sheets->written = [];
    $this->write($link);
    expect($this->sheets->written)->toHaveCount(1)->and($this->lines($link)[0]['Etapa'])->toBe('Cotizado')
        ->and(collect($this->sheets->written[0]['changes']->cells)->contains(fn (SheetCell $c) => $c->column === 0))->toBeFalse();   // el código no se corrige

    // Volvió a quedar como estaba en la hoja: ni una llamada.
    $this->sheets->calls = [];
    $this->changed($lead, ['stage' => 'new']);
    $this->changed($lead, ['stage' => 'quoted']);
    $this->write($link);
    expect($this->sheets->calls)->toBe([])->and(SheetRow::withoutWorkspaceScope()->value('pending'))->toBeFalse();
});

it('respeta lo que la persona hizo: sus columnas, su orden, sus filas y dónde puso las nuestras', function () {
    [$ana, $luis] = [$this->lead(), $this->lead(contact: $this->person('Luis Peña', '+573004445566', 'luis@example.com'))];
    $link = $this->write($this->keep(columns: ['name', 'stage', 'value'], days: 30));
    // Puso una columna suya en medio, un letrero arriba, una fila de total abajo y ordenó por nombre al revés.
    $this->sheets->edit($link->file_id, $link->tab_id, function (array $rows): array {
        $rows = array_map(fn (array $r): array => [$r[1], '', $r[2], $r[0], $r[3]], $rows);
        [$rows[0][1], $rows[1][1], $rows[2][1]] = ['Mis notas', 'llamar el lunes', 'pidió descuento'];

        return [['CLIENTES DE FEBRERO'], [], $rows[0], $rows[2], $rows[1], ['Total', '', '', '', '500000']];
    });
    $this->changed($ana, ['stage' => 'quoted']);
    $this->lead(contact: $this->person('Zoe', null, 'zoe@example.com'));
    $this->write($link);

    $rows = $this->sheet($link);
    expect($rows[0])->toBe(['CLIENTES DE FEBRERO'])->and($rows[2])->toBe(['Nombre', 'Mis notas', 'Etapa', 'Código', 'Valor'])
        ->and($rows[3])->toBe(['Luis Peña', 'pidió descuento', 'Nuevo', $luis->publicId(), '250000'])
        ->and($rows[4])->toBe(['Ana María Gómez', 'llamar el lunes', 'Cotizado', $ana->publicId(), '250000'])
        ->and($rows[5])->toBe(['Total', '', '', '', '500000'])
        ->and(array_slice($rows[6], 0, 3))->toBe(['Zoe', '', 'Nuevo'])->and($rows)->toHaveCount(7);
});

it('si ordenan la hoja en el segundo en que se escribe, cada quien queda con lo suyo', function () {
    $people = collect(['Ana', 'Beto', 'Carla', 'Diego'])->map(fn (string $name) => $this->lead(['value_ws' => 100 * strlen($name)], $this->person($name, null, strtolower($name).'@example.com')));
    $link = $this->write($this->keep(columns: ['name', 'stage', 'value'], days: 30));
    $this->sheets->edit($link->file_id, $link->tab_id, function (array $rows): array {
        $rows[] = ['', 'Mi fila', '', ''];

        return array_map(fn (array $r, int $i): array => [...$r, $i === 0 ? 'Notas' : 'nota de '.$r[1]], $rows, array_keys($rows));
    });
    $this->changed($people[0], ['stage' => 'quoted']);
    $this->changed($people[3], ['stage' => 'lost', 'value_ws' => 900]);
    $this->sheets->before('change', fn () => $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => [$rows[0], ...array_reverse(array_slice($rows, 1))]));
    $link = $this->write($link);

    $by = collect($this->lines($link))->keyBy('Notas');
    expect($by['nota de Ana'])->toMatchArray(['Código' => $people[0]->publicId(), 'Nombre' => 'Ana', 'Etapa' => 'Cotizado', 'Valor' => '300'])
        ->and($by['nota de Beto'])->toMatchArray(['Código' => $people[1]->publicId(), 'Nombre' => 'Beto', 'Etapa' => 'Nuevo', 'Valor' => '400'])
        ->and($by['nota de Carla'])->toMatchArray(['Código' => $people[2]->publicId(), 'Nombre' => 'Carla', 'Etapa' => 'Nuevo', 'Valor' => '500'])
        ->and($by['nota de Diego'])->toMatchArray(['Código' => $people[3]->publicId(), 'Nombre' => 'Diego', 'Etapa' => 'Perdido', 'Valor' => '900'])
        ->and($by)->toHaveCount(5)->and($link->problem)->toBeNull()
        ->and(SheetRow::withoutWorkspaceScope()->where('pending', true)->count())->toBe(0);
});

it('si el proceso se corta justo después de agregar, la fila no se repite', function () {
    $lead = $this->lead();
    $link = $this->keep(days: 30);
    $this->sheets->after('change', fn () => throw new RuntimeException('corte'));
    expect(fn () => $this->write($link))->toThrow(RuntimeException::class, 'corte');
    expect(SheetRow::withoutWorkspaceScope()->value('state'))->toBe('sending')->and($this->lines($link))->toHaveCount(1);

    $this->write($link);
    expect($this->lines($link))->toHaveCount(1)->and($this->lines($link)[0]['Código'])->toBe($lead->publicId())->and(SheetRow::withoutWorkspaceScope()->first())->toMatchArray(['state' => 'written', 'pending' => false]);
});

it('una que Google no confirmó se busca antes de repetirla, y se repite solo si de verdad no quedó', function () {
    $this->lead();
    $link = $this->keep(days: 30);
    // Quedó escrita, pero la respuesta se perdió.
    $this->sheets->after('change', fn () => throw new SheetsError('connection'));
    $link = $this->write($link);
    expect($link->status)->toBe('on')->and($link->problem)->toBe('connection')->and($link->next_at?->isFuture())->toBeTrue()->and($this->lines($link))->toHaveCount(1);
    $link = $this->write($link);
    expect($this->lines($link))->toHaveCount(1)->and($link->problem)->toBeNull()->and($link->next_at)->toBeNull();

    // No quedó: Google todavía puede estar en eso, así que se espera antes de volver a agregarla.
    $this->lead(contact: $this->person('Luis', null, 'luis@example.com'));
    $this->sheets->before('change', fn () => throw new SheetsError('connection'));
    $this->write($link);
    $this->write($link);
    expect($this->lines($link))->toHaveCount(1);
    $this->travel(SheetWriter::UNSURE + 5)->seconds();
    $this->write($link);
    expect($this->lines($link))->toHaveCount(2)->and($this->lines($link)[1]['Nombre'])->toBe('Luis');
    $this->write($link);
    expect($this->lines($link))->toHaveCount(2);
});

it('dos procesos a la vez no agregan dos veces la misma fila', function () {
    $this->lead();
    $link = $this->keep(days: 30);
    // El segundo entra justo antes de que el primero escriba. Con el candado no hace nada; sin él (Redis se reinició), la base dice que esa fila ya la mandó otro.
    $this->sheets->before('change', fn () => $this->write($link));
    $this->write($link);
    expect($this->lines($link))->toHaveCount(1);

    $this->lead(contact: $this->person('Luis', null, 'luis@example.com'));
    $this->sheets->before('change', function () use ($link): void {
        Cache::flush();
        $this->write($link);
    });
    $this->write($link);
    expect($this->lines($link))->toHaveCount(2)->and(SheetRow::withoutWorkspaceScope()->where('state', 'written')->count())->toBe(2);
});

it('lo que cambia mientras se escribe queda pendiente para la vuelta siguiente', function () {
    $lead = $this->lead();
    $link = $this->keep(days: 30);
    $this->sheets->before('change', fn () => $this->changed($lead, ['stage' => 'quoted']));
    $this->write($link);
    expect($this->lines($link)[0]['Etapa'])->toBe('Nuevo')->and(SheetRow::withoutWorkspaceScope()->value('pending'))->toBeTrue();
    $this->write($link);
    expect($this->lines($link)[0]['Etapa'])->toBe('Cotizado')->and(SheetRow::withoutWorkspaceScope()->value('pending'))->toBeFalse();
});

it('con el límite de Google espera lo que pide y sigue donde iba, sin avisar a nadie', function () {
    foreach (range(1, 3) as $n) {
        $this->lead(contact: $this->person("Persona {$n}", null, "p{$n}@example.com"));
    }
    $link = $this->keep(days: 90);
    $this->sheets->before('change', fn () => $this->sheets->fail('busy'));
    $link = $this->write($link);
    expect($link)->toMatchArray(['status' => 'on', 'problem' => 'busy'])->and((int) now()->diffInSeconds($link->next_at))->toBe(30)
        ->and($this->lines($link))->toBe([])->and(SheetRow::withoutWorkspaceScope()->where('state', 'new')->where('pending', true)->count())->toBe(3);
    $link = $this->write($link);
    expect($this->lines($link))->toHaveCount(3)->and($link->problem)->toBeNull();
});

it('si Google rechaza lo que se escribe, insiste varias veces antes de avisar, avisa una sola vez y ofrece seguir en otra parte', function () {
    Mail::fake();
    $this->lead(contact: $this->person('Ana'));
    $link = $this->keep(columns: ['name', 'stage'], days: 30);
    $again = function () use ($link) {
        $this->sheets->fail('rejected');

        return $this->write($link);
    };
    foreach (range(1, 5) as $time) {
        expect($again())->toMatchArray(['status' => 'on', 'problem' => 'rejected', 'tries' => $time]);
    }
    Mail::assertNothingSent();

    expect(ExportProblems::of($again()))->toBe(['reason' => 'rejected', 'text' => 'Google rechazó lo que intentamos escribir varias veces seguidas.', 'fixes' => ['retry', 'tab', 'new']]);
    foreach (range(1, 8) as $_) {
        expect($again()->status)->toBe('broken');
    }
    Mail::assertSentCount(1);
    // Lo arreglaron allá: sigue sola, con todo.
    $link = $this->write($link);
    expect($link)->toMatchArray(['status' => 'on', 'problem' => null, 'tries' => 0])->and(array_column($this->lines($link), 'Nombre'))->toBe(['Ana']);
});

it('una fila que la persona borró no vuelve, ni siquiera si la quita mientras se escribe', function () {
    [$ana, $luis] = [$this->lead(), $this->lead(contact: $this->person('Luis', null, 'luis@example.com'))];
    $link = $this->write($this->keep(columns: ['name', 'stage'], days: 30));
    $without = fn (string $code) => fn () => $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => array_values(array_filter($rows, fn (array $r): bool => $r[0] !== $code)));
    $without($ana->publicId())();
    $this->changed($ana, ['stage' => 'quoted']);
    $this->write($link);
    $this->changed($ana, ['stage' => 'new']);
    $this->write($link);
    expect(array_column($this->lines($link), 'Nombre'))->toBe(['Luis'])->and(SheetRow::withoutWorkspaceScope()->where('record_id', $ana->id)->value('state'))->toBe('gone');

    // Google rechaza corregir una fila que acaban de quitar: se vuelve a mirar, y lo nuevo de ese minuto entra igual.
    $this->changed($luis, ['stage' => 'quoted']);
    $this->lead(contact: $this->person('Zoe', null, 'zoe@example.com'));
    $this->sheets->before('change', $without($luis->publicId()));
    $link = $this->write($link);
    expect(array_column($this->lines($link), 'Nombre'))->toBe(['Zoe'])->and($link->problem)->toBeNull();
});

it('si mueven una columna en ese segundo, lo escrito queda en su sitio', function () {
    [$ana, $luis] = [$this->lead(), $this->lead(contact: $this->person('Luis', null, 'luis@example.com'))];
    $link = $this->write($this->keep(columns: ['name', 'stage', 'value'], days: 30));
    $this->changed($ana, ['stage' => 'quoted']);
    $this->lead(contact: $this->person('Zoe', null, 'zoe@example.com'));
    // Agrega una columna suya al principio: las nuestras se corren una a la derecha.
    $this->sheets->before('change', fn () => $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => array_map(fn (array $r, int $i): array => [$i === 0 ? 'Prioridad' : '', ...$r], $rows, array_keys($rows))));
    $this->write($link);

    $lines = $this->lines($link);
    expect($this->sheet($link)[0])->toBe(['Prioridad', 'Código', 'Nombre', 'Etapa', 'Valor'])->and($lines)->toHaveCount(3)
        ->and($lines[0])->toBe(['Prioridad' => '', 'Código' => $ana->publicId(), 'Nombre' => 'Ana María Gómez', 'Etapa' => 'Cotizado', 'Valor' => '250000'])
        ->and($lines[1])->toBe(['Prioridad' => '', 'Código' => $luis->publicId(), 'Nombre' => 'Luis', 'Etapa' => 'Nuevo', 'Valor' => '250000'])
        ->and($lines[2])->toMatchArray(['Prioridad' => '', 'Nombre' => 'Zoe', 'Etapa' => 'Nuevo', 'Valor' => '250000'])
        ->and(SheetRow::withoutWorkspaceScope()->where('pending', true)->count())->toBe(0);
});

it('un título que la persona cambió se reconoce por lo que tiene escrito', function () {
    $lead = $this->lead(['value_ws' => 1250000]);
    $link = $this->write($this->keep(columns: ['created_at', 'name', 'value', 'stage'], days: 30));
    // Le cambió el nombre a tres columnas, y a la plata le puso el formato que quiso.
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => [['ID', 'Fecha', 'Nombre', 'Cuánto', 'Etapa'], ['', '', 'Una fila mía', '', ''], [$rows[1][0], '10/02/2027 10:00:00', $rows[1][2], '$ 1.250.000', $rows[1][4]]]);
    $this->changed($lead, ['stage' => 'quoted']);
    $link = $this->write($link);
    expect($link->status)->toBe('on')->and($link->layout['renamed'])->toEqual(['code' => 'ID', 'created_at' => 'Fecha', 'value' => 'Cuánto'])
        ->and($this->sheet($link)[2])->toBe([$lead->publicId(), '10/02/2027 10:00', 'Ana María Gómez', '1250000', 'Cotizado'])->and($this->sheet($link)[1])->toBe(['', '', 'Una fila mía', '', '']);
    // Y se queda con ese nombre aunque después mueva la columna.
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => array_map(fn (array $r): array => array_reverse($r), $rows));
    $this->changed($lead, ['value_ws' => 990000]);
    $this->write($link);
    expect($this->sheet($link)[2])->toBe(['Cotizado', '990000', 'Ana María Gómez', '10/02/2027 10:00', $lead->publicId()]);
});

it('un título cambiado se reconoce aunque la hoja esté recién hecha o el dato de esa columna acabe de cambiar', function () {
    $link = $this->write($this->keep(columns: ['name', 'stage', 'value']));
    $title = fn (int $column, string $to) => $this->sheets->edit($link->file_id, $link->tab_id, function (array $rows) use ($column, $to): array {
        $rows[0][$column] = $to;

        return $rows;
    });
    // Sin ninguna fila todavía, le pone sus palabras.
    $title(0, 'Ref');
    $title(2, 'Va en');
    $lead = $this->lead();
    $link = $this->write($link);
    expect($link->status)->toBe('on')->and($this->lines($link))->toBe([['Ref' => $lead->publicId(), 'Nombre' => 'Ana María Gómez', 'Va en' => 'Nuevo', 'Valor' => '250000']]);

    // Con una sola fila, y justo cuando cambia ese dato.
    $title(3, 'Presupuesto');
    $this->changed($lead, ['value_ws' => 900000]);
    $link = $this->write($link);
    expect($link->status)->toBe('on')->and($this->lines($link)[0]['Presupuesto'])->toBe('900000');

    // Las huellas no dicen qué tenía cada celda, y las de alguien que se borró se van con su fila.
    expect(json_encode($link->layout))->toContain($lead->publicId())->not->toContain('Ana')->not->toContain('900000');
    $this->in(fn () => $lead->delete());
    expect(json_encode($this->write($link)->layout))->not->toContain($lead->publicId());
});

it('si en una hoja sin filas quitó la última columna y puso ahí una suya, pregunta en vez de llenarla', function () {
    $link = $this->write($this->keep(columns: ['name', 'stage', 'value']));
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => [['Código', 'Nombre', 'Etapa', 'Mis notas']]);
    $this->lead();
    $link = $this->write($link);
    expect($link)->toMatchArray(['status' => 'broken', 'problem' => 'column_missing', 'problem_detail' => 'Valor'])->and($this->sheet($link))->toHaveCount(1);
});

it('con un título borrado, ajeno o repetido se detiene sin escribir donde no va', function (Closure $edit, string $problem, string $detail) {
    $lead = $this->lead();
    $link = $this->write($this->keep(columns: ['name', 'stage', 'value'], days: 30));
    $this->sheets->edit($link->file_id, $link->tab_id, $edit);
    $before = $this->sheet($link);
    $this->changed($lead, ['stage' => 'quoted', 'value_ws' => 1]);
    $link = $this->write($link);
    expect($link)->toMatchArray(['status' => 'broken', 'problem' => $problem, 'problem_detail' => $detail])->and($this->sheet($link))->toBe($before)
        ->and(SheetRow::withoutWorkspaceScope()->value('pending'))->toBeTrue()->and($link->next_at?->isFuture())->toBeTrue();
    // Lo arregla a mano y sigue sola, con lo que estaba pendiente.
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => [['Código', 'Nombre', 'Etapa', 'Valor'], [$rows[1][0], 'x', 'x', 'x']]);
    $link = $this->write($link);
    expect($link)->toMatchArray(['status' => 'on', 'problem' => null, 'problem_detail' => null])->and($this->lines($link)[0])->toMatchArray(['Nombre' => 'Ana María Gómez', 'Etapa' => 'Cotizado', 'Valor' => '1']);
})->with([
    'le quitó el título' => [fn (array $r): array => [['Código', 'Nombre', 'Etapa', ''], $r[1]], 'column_missing', 'Valor'],
    'borró la columna' => [fn (array $r): array => [['Código', 'Nombre', 'Valor'], [$r[1][0], $r[1][1], $r[1][3]]], 'column_missing', 'Etapa'],
    'la borró y puso ahí una suya' => [fn (array $r): array => [['Código', 'Nombre', 'Mis notas', 'Valor'], [$r[1][0], $r[1][1], 'llamar el lunes', $r[1][3]]], 'column_missing', 'Etapa'],
    'agregó otra con el mismo nombre' => [fn (array $r): array => [[...$r[0], 'etapa '], [...$r[1], 'fría']], 'column_twice', 'Etapa'],
]);

it('la pestaña con otro nombre sigue; sin la pestaña, sin el archivo o sin permiso, se detiene solo esa hoja', function () {
    $lead = $this->lead();
    $link = $this->write($this->keep(days: 30));
    $other = $this->write($this->keep('contacts', days: 30, file: $link->file_id));
    expect($other->file_id)->toBe($link->file_id)->and($other->tab_id)->not->toBe($link->tab_id)->and($this->lines($other))->toHaveCount(1);

    $this->sheets->renameTab($link->file_id, 'Clientes interesados', 'Interesados de febrero');
    $this->changed($lead, ['stage' => 'quoted']);
    expect($this->write($link)->status)->toBe('on')->and($this->lines($link)[0]['Etapa'])->toBe('Cotizado');

    $this->sheets->removeTab($link->file_id, 'Interesados de febrero');
    $this->changed($lead, ['stage' => 'new']);
    expect($this->write($link))->toMatchArray(['status' => 'broken', 'problem' => 'tab'])->and($this->write($other)->status)->toBe('on');
    $this->sheets->removeFile($link->file_id);
    $this->in(fn () => ExportQueue::refresh($other, true));
    expect($this->write($other))->toMatchArray(['status' => 'broken', 'problem' => 'gone']);
    $this->sheets->disconnect($this->ws->id);
    $link = $this->write($link);
    expect($link)->toMatchArray(['status' => 'broken', 'problem' => 'auth', 'next_at' => null])->and(SheetRow::withoutWorkspaceScope()->where('link_id', $link->id)->value('pending'))->toBeTrue();
});

it('trae lo de antes de a 500 filas por vuelta y lo nuevo pasa primero', function () {
    $contact = $this->person();
    $pipeline = $this->pipeline();
    DB::table('leads')->insert(array_map(fn (int $n): array => ['id' => sprintf('01J%023d', $n), 'workspace_id' => $this->ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => $contact->id, 'stage' => 'new',
        'origin' => 'form', 'service' => 'Obra '.$n, 'created_at' => now()->subDays(40)->addMinutes($n), 'updated_at' => now()], range(1, 620)));
    $link = $this->keep(columns: ['service'], days: 90);
    $this->write($link);
    $this->lead(['service' => 'La de hoy']);
    expect($this->lines($link))->toHaveCount(500)->and($this->lines($link)[0]['Servicio'])->toBe('Obra 1')->and($this->sheets->written)->toHaveCount(1);
    $this->write($link);
    $services = array_column($this->lines($link), 'Servicio');
    expect($services)->toHaveCount(621)->and($services)->toContain('La de hoy')->and(array_unique($services))->toHaveCount(621)
        ->and(SheetRow::withoutWorkspaceScope()->where('pending', true)->count())->toBe(0);
});

it('llena, corrige lo que ya tiene, no agrega más y avisa una sola vez aunque se vuelva a mirar', function () {
    Mail::fake();
    $ana = $this->lead(contact: $this->person('Ana'));
    $link = $this->write($this->keep(columns: ['name', 'stage'], days: 30));
    // Las que faltan para el tope, sin escribirlas una por una.
    DB::insert('INSERT INTO sheet_rows (workspace_id, link_id, record, record_id, state, pending) SELECT ?, ?, "lead", CONCAT("X", seq), "gone", 0 FROM seq_1_to_'.(SheetWriter::TAB_ROWS - 1), [$this->ws->id, $link->id]);
    $this->changed($ana, ['stage' => 'quoted']);
    $this->lead(contact: $this->person('Luis', null, 'luis@example.com'));

    $link = $this->write($link);
    expect($link->status)->toBe('broken')->and($link->problem)->toBe('full')
        ->and($this->lines($link))->toHaveCount(1)->and($this->lines($link)[0])->toMatchArray(['Nombre' => 'Ana', 'Etapa' => 'Cotizado']);
    $since = $link->problem_at;
    foreach ([15, 60, 360] as $minutes) {
        $this->travel($minutes + 1)->minutes();
        $link = $this->write($link);
    }
    expect($link->status)->toBe('broken')->and($link->problem_at->equalTo($since))->toBeTrue()->and($link->next_at->greaterThan(now()->addHours(5)))->toBeTrue();
    Mail::assertSentCount(1);
});

it('solo entra lo de la fecha elegida en adelante, y lo que ya entró se sigue corrigiendo aunque cambie de embudo', function () {
    $old = $this->lead();
    $this->in(fn () => $old->forceFill(['created_at' => now()->subDays(45)])->save());
    $other = $this->in(fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Obras grandes', 'is_default' => false,
        'stages' => [['key' => 'visit', 'label' => 'Visita técnica', 'color' => 'gray'], ['key' => 'won', 'label' => 'Ganado', 'color' => 'green', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'color' => 'red', 'kind' => 'lost']]]));
    [$mine, $theirs] = [$this->lead(), $this->lead(['pipeline_id' => $other->id, 'stage' => 'visit'], $this->person('Luis', null, 'luis@example.com'))];
    $link = $this->write($this->keep(columns: ['name', 'pipeline', 'stage'], days: 30, options: ['pipeline_id' => $this->pipeline()->id]));
    $this->changed($theirs, ['value_ws' => 90000]);
    $this->changed($old, ['stage' => 'quoted']);
    $this->write($link);
    expect($link->tab_name)->toBe('Ventas')->and($this->lines($link))->toBe([['Código' => $mine->publicId(), 'Nombre' => 'Ana María Gómez', 'Embudo' => 'Ventas', 'Etapa' => 'Nuevo']]);

    $this->changed($mine, ['pipeline_id' => $other->id, 'stage' => 'visit']);
    $this->write($link);
    expect($this->lines($link))->toHaveCount(1)->and($this->lines($link)[0])->toMatchArray(['Embudo' => 'Obras grandes', 'Etapa' => 'Visita técnica']);
});

it('un nombre que empieza por «=» se guarda como texto y lo que no hay queda vacío', function () {
    $this->lead(['value_ws' => null], $this->person('=HYPERLINK("http://malo.test") Pérez', null, 'x@example.com'));
    $link = $this->write($this->keep(columns: ['name', 'phone', 'value'], days: 30));
    expect($this->lines($link)[0])->toMatchArray(['Nombre' => '=HYPERLINK("http://malo.test") Pérez', 'Teléfono' => '', 'Valor' => '']);
});

it('la fila de un registro que ya no existe queda vacía, con su código y la marca de por qué', function () {
    [$ana, $luis] = [$this->lead(), $this->lead(contact: $this->person('Luis', null, 'luis@example.com'))];
    $link = $this->write($this->keep(columns: ['created_at', 'name', 'stage'], days: 30));
    $this->in(fn () => $ana->delete());
    $this->write($link);
    expect($this->lines($link)[0])->toBe(['Código' => $ana->publicId(), 'Llegó el' => '', 'Nombre' => 'Se borró en la app', 'Etapa' => ''])
        ->and($this->lines($link)[1]['Nombre'])->toBe('Luis')->and(DB::table('sheet_rows')->pluck('record_id')->all())->toBe([$luis->id]);
});
