<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Actions\RevertContactMerge;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Support\ContactDataPdf;
use App\Domain\Sheets\Exports\ExportSweep;
use App\Domain\Sheets\Models\SheetLink;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Sheets\Support\SheetsWorld;

/*
 * Las personas y sus filas en una hoja (0.90.0): borrar a alguien vacía lo suyo también allá, unir dos contactos no repite filas y deshacer
 * la unión las devuelve.
 */

uses(SheetsWorld::class);

beforeEach(fn () => $this->setUpSheets());

it('borrar los datos de alguien vacía sus filas, también en una hoja en pausa, y deja el pedido sin la persona', function () {
    $ana = $this->person();
    [$lead, $other] = [$this->lead(contact: $ana), $this->lead(contact: $this->person('Luis', null, 'luis@example.com'))];
    $order = $this->order(180000, contact: $ana);
    $links = ['leads' => $this->keep('leads', ['name', 'phone', 'stage'], 30), 'contacts' => $this->keep('contacts', ['name', 'phone', 'email'], 30), 'sales' => $this->keep('sales', ['name', 'phone', 'value'], 30)];
    array_map(fn (SheetLink $l) => $this->write($l), $links);
    DB::table('sheet_links')->where('id', $links['contacts']->id)->update(['status' => 'off']);

    $counts = $this->in(fn () => app(DeleteContactData::class)->handle($this->ws, $ana->refresh(), $this->owner->id));
    expect($counts['sheet_rows'])->toBe(3)->and(DB::table('sheet_rows')->where('contact_id', $ana->id)->count())->toBe(0);
    array_map(fn (SheetLink $l) => $this->write($l), $links);

    $leads = collect($this->lines($links['leads']))->keyBy('Código');
    expect($leads[$lead->publicId()])->toBe(['Código' => $lead->publicId(), 'Nombre' => 'Se borró en la app', 'Teléfono' => '', 'Etapa' => ''])
        ->and($leads[$other->publicId()]['Nombre'])->toBe('Luis')
        ->and(collect($this->lines($links['contacts']))->firstWhere('Código', $ana->publicId()))->toMatchArray(['Nombre' => 'Se borró en la app', 'Teléfono' => '', 'Correo' => ''])
        ->and($this->lines($links['sales']))->toBe([['Código' => 'ord_'.$order, 'Cliente' => '', 'Teléfono' => '', 'Valor' => '180000']]);
    foreach ($links as $link) {
        expect(json_encode($this->sheet($link)))->not->toContain('Ana')->not->toContain('300111')->not->toContain('ana@example.com');
    }
    // Nada queda por hacer: las filas vaciadas salen de la cola y las del pedido siguen al día.
    expect(DB::table('sheet_rows')->where('pending', true)->count())->toBe(0)->and(DB::table('sheet_rows')->whereNotNull('erase')->count())->toBe(0);
});

it('lo que todavía no había salido de alguien que se borró nunca llega a la hoja', function () {
    $link = $this->write($this->keep(days: 0));
    $ana = $this->person();
    $this->lead(contact: $ana);
    expect(DB::table('sheet_rows')->count())->toBe(1);
    $this->in(fn () => app(DeleteContactData::class)->handle($this->ws, $ana->refresh(), $this->owner->id));
    $this->write($link);
    expect($this->lines($link))->toBe([])->and(DB::table('sheet_rows')->count())->toBe(0);
});

it('unir dos contactos no repite filas, y deshacerlo devuelve a cada uno la suya', function () {
    [$ana, $twin] = [$this->person(), $this->person('Anita', '+573004445566', null)];
    $lead = $this->lead(contact: $twin);
    [$people, $leads] = [$this->keep('contacts', ['name', 'phone', 'email'], 30), $this->keep('leads', ['name', 'phone'], 30)];
    $write = fn () => array_map(fn (SheetLink $l) => $this->write($l), [$people, $leads]);
    $write();

    $this->in(fn () => app(MergeContacts::class)->handle($ana->refresh(), $twin->refresh(), 'manual'));
    $write();
    $rows = collect($this->lines($people))->keyBy('Código');
    expect($rows)->toHaveCount(2)->and($rows[$ana->publicId()])->toMatchArray(['Nombre' => 'Ana María Gómez', 'Correo' => 'ana@example.com'])
        ->and($rows[$twin->publicId()])->toMatchArray(['Nombre' => 'Se unió con otro cliente', 'Teléfono' => '', 'Correo' => ''])
        ->and($this->lines($leads))->toBe([['Código' => $lead->publicId(), 'Nombre' => 'Ana María Gómez', 'Teléfono' => $ana->refresh()->phone]]);

    // El repaso de la noche no la vuelve a llenar ni la toma por borrada.
    $this->in(fn () => app(ExportSweep::class)->handle(SheetLink::query()->find($people->id)));
    $write();
    expect(collect($this->lines($people))->keyBy('Código')[$twin->publicId()]['Nombre'])->toBe('Se unió con otro cliente');

    $this->in(fn () => app(RevertContactMerge::class)->handle(ContactMerge::query()->firstOrFail()));
    $write();
    expect(collect($this->lines($people))->keyBy('Código')[$twin->publicId()])->toMatchArray(['Nombre' => 'Anita', 'Teléfono' => '+573004445566'])
        ->and($this->lines($leads)[0])->toMatchArray(['Nombre' => 'Anita', 'Teléfono' => '+573004445566'])->and($this->lines($people))->toHaveCount(2);
});

it('la copia de sus datos dice en qué hojas del negocio está, sin el nombre del archivo', function () {
    $ana = $this->person();
    $this->lead(contact: $ana);
    $this->write($this->keep(days: 30));
    $data = $this->in(fn () => app(ExportContactData::class)->handle($this->ws, $ana->refresh()));
    expect($data['spreadsheets'])->toBe([['what' => 'Clientes interesados', 'rows' => 1, 'since' => now()->utc()->toDateTimeString()]]);
    $section = collect($this->in(fn () => ContactDataPdf::view($this->ws, $data))['sections'])->firstWhere('title', 'Copias en hojas de cálculo del negocio');
    expect($section['rows'])->toBe([['Clientes interesados', '1', '10 feb. 2027']]);
});
