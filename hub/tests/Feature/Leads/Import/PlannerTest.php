<?php

use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Services\Leads\Import\Choices;
use App\Domain\Services\Leads\Import\Step;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImportRow;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';
require_once __DIR__.'/ImportRuns.php';

/* Qué se hace con cada fila del archivo (0.92.0): quién es la persona, cómo queda la venta y por qué. */

beforeEach(function () {
    $this->travelTo('2026-12-24 15:00:00'); // las 10 a. m. en Bogotá
    Storage::fake('local');
    leadsSetUp($this);
});

/** @param  array<int, Step>  $steps  @return array<int, string> */
function outcomes(array $steps): array
{
    return array_map(fn (Step $s) => $s->outcome, $steps);
}

it('lleva cada venta a su etapa y a su estado, con sus fechas', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Producto' => 'Portón', 'Valor' => '$ 3.200.000', 'Etapa' => 'Cotizado', 'Estado' => 'Abierto', 'Fecha' => '02/11/2026', 'Fecha de cierre' => '30/12/2026'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Producto' => 'Reja', 'Valor' => '$ 1.500.000', 'Etapa' => 'Cotizado', 'Estado' => 'Ganado', 'Fecha' => '15/10/2026', 'Fecha de cierre' => '25/10/2026'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Producto' => 'Reja', 'Valor' => '', 'Etapa' => 'Cotizado', 'Estado' => 'Perdido', 'Fecha' => '01/09/2026', 'Fecha de cierre' => '05/09/2026', 'Motivo de pérdida' => 'Muy caro'],
    ]));

    expect(outcomes($steps))->toBe([2 => 'created', 3 => 'created', 4 => 'created'])
        ->and(array_map(fn (Step $s) => [$s->state, $s->stage], $steps))->toBe([2 => ['open', 'proposal'], 3 => ['won', 'won'], 4 => ['lost', 'lost']])
        ->and([$steps[2]->row->value, $steps[4]->row->value, $steps[4]->reason])->toBe(['3200000.00', null, 'Muy caro'])
        ->and($steps[2]->createdAt->toIso8601String())->toBe('2026-11-02T17:00:00+00:00')->and($steps[2]->closedAt)->toBeNull()
        ->and($steps[3]->closedAt->toIso8601String())->toBe('2026-10-25T17:00:00+00:00')
        ->and(array_filter(array_map(fn (Step $s) => $s->problems, $steps)))->toBe([]);
});

it('una cerrada sin fecha queda con la última que se sepa de ella y lo dice; nada queda después de haber llegado', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Estado' => 'Ganado', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Estado' => 'Perdido', 'Fecha' => ''],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Estado' => 'Ganado', 'Fecha' => '24/03/2027'],
        ['Nombre' => 'Eva Mora', 'Celular' => '3202223344', 'Estado' => 'Nuevo', 'Fecha' => '24/03/2027', 'Cierre' => '30/03/2027'],
    ], change: fn (Choices $c) => $c->order = 'dmy'));

    expect($steps[2]->closedAt->toDateString())->toBe('2026-11-02')->and($steps[2]->problems)->toBe(['No dice cuándo se ganó: quedó con la fecha 02/11/2026.'])
        ->and($steps[3]->closedAt->toIso8601String())->toBe('2026-12-24T14:59:59+00:00')->and($steps[3]->problems)->toBe(['No dice cuándo se perdió: quedó con la fecha 24/12/2026.'])
        ->and($steps[4]->closedAt->toIso8601String())->toBe('2026-12-24T14:59:59+00:00')
        ->and($steps[5]->createdAt->toIso8601String())->toBe('2026-12-24T14:59:59+00:00');
});

it('sin teléfono ni correo no entra y dice por qué', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '', 'Correo' => '', 'Producto' => 'Reja'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '12', 'Correo' => 'luis', 'Producto' => 'Reja'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Correo' => '', 'Producto' => 'Reja'],
    ]));

    expect(outcomes($steps))->toBe([2 => 'rejected', 3 => 'rejected', 4 => 'created'])
        ->and($steps[2]->problems)->toBe(['No trae un teléfono ni un correo que sirva: no habría cómo contactar a esta persona.'])
        ->and(count($steps[3]->problems))->toBeGreaterThan(1);
});

it('el mismo teléfono con y sin indicativo es la misma persona, aunque el nombre cambie un poco', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '300 123 4567', 'Producto' => 'Portón', 'Estado' => 'Ganado', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'ANA MARÍA RUIZ', 'Celular' => '+57 (300) 123-4567', 'Producto' => 'Reja', 'Estado' => 'Ganado', 'Fecha' => '15/11/2026'],
        ['Nombre' => 'Ana', 'Celular' => '573001234567', 'Producto' => 'Puerta', 'Estado' => 'Nuevo', 'Fecha' => '16/11/2026'],
    ]));

    expect(array_unique(array_map(fn (Step $s) => $s->who, $steps)))->toHaveCount(1)->and(outcomes($steps))->toBe([2 => 'created', 3 => 'created', 4 => 'created']);
});

it('la línea de una oficina o un correo «info@» no juntan a dos personas distintas', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '6011112233', 'Correo' => 'ana@empresa.co', 'Producto' => 'Reja'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '6011112233', 'Correo' => 'luis@empresa.co', 'Producto' => 'Portón'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Correo' => 'info@otra.co', 'Producto' => 'Reja'],
        ['Nombre' => 'Eva Mora', 'Celular' => '3202223344', 'Correo' => 'info@otra.co', 'Producto' => 'Portón'],
    ]));

    expect(array_unique(array_map(fn (Step $s) => $s->who, $steps)))->toHaveCount(4)->and(outcomes($steps))->toBe([2 => 'created', 3 => 'created', 4 => 'created', 5 => 'created'])
        ->and($steps[3]->problems)->toBe(['Ese teléfono ya es de otra persona: aquí no se guardó.'])->and($steps[5]->problems)->toBe(['Ese correo ya es de otra persona: aquí no se guardó.'])
        ->and($steps[2]->problems)->toBe([]);
});

it('de varias abiertas de la misma persona sigue la más reciente y las demás se anotan en ella', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Producto' => 'Portón', 'Estado' => 'Nuevo', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Producto' => 'Reja', 'Estado' => 'Cotizado', 'Fecha' => '15/11/2026'],
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Producto' => 'Puerta', 'Estado' => 'Ganado', 'Fecha' => '16/10/2026'],
    ]));

    expect(outcomes($steps))->toBe([2 => 'joined', 3 => 'created', 4 => 'created']);
});

it('la misma venta en dos filas entra una vez, y una que ya se trajo no vuelve a entrar', function () {
    $row = ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Producto' => 'Portón', 'Estado' => 'Nuevo', 'Fecha' => '02/11/2026'];
    $import = importDraft($this, [$row, $row, ['Producto' => 'Reja', 'Estado' => 'Ganado'] + $row]);
    $steps = importSteps($this, $import);

    expect(outcomes($steps))->toBe([2 => 'created', 3 => 'repeated', 4 => 'created'])->and($steps[3]->of)->toBe(2);

    leadsRun($this, fn () => LeadImportRow::query()->create(['workspace_id' => $this->ws->id, 'lead_import_id' => $import->id, 'line' => 2, 'outcome' => 'created',
        'ref' => BlindIndex::value($this->ws->id, 'lead_import', $steps[2]->row->mark)]));
    expect(outcomes(importSteps($this, $import)))->toBe([2 => 'known', 3 => 'repeated', 4 => 'created']);
});

it('en un programa conocido, el identificador de la venta basta aunque haya cambiado de etapa', function () {
    $row = ['ID' => '77', 'Nombre completo (contacto)' => 'Ana Ruiz', 'Teléfono (contacto)' => '3001234567', 'Etapa' => 'Nuevo'];
    $rows = [$row, ['Etapa' => 'Cotizado'] + $row];

    expect(outcomes(importSteps($this, importDraft($this, $rows, 'kommo'))))->toBe([2 => 'created', 3 => 'repeated'])
        // En una hoja de cálculo «ID» puede ser la cédula: son dos ventas.
        ->and(outcomes(importSteps($this, importDraft($this, $rows, 'sheet'))))->not->toContain('repeated');
});

it('a quien ya está lo encuentra por su teléfono o su correo, y completa su venta abierta o no la toca', function () {
    $ana = leadsContact($this, ['phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')]);
    $luis = leadsContact($this, ['first_name' => 'Luis', 'last_name' => 'Díaz', 'email' => 'luis@ejemplo.co']);
    leadsRun($this, fn () => ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $luis->id, 'type' => 'phone_hash', 'value' => BlindIndex::phone($this->ws->id, '+573109876543'), 'first_seen_at' => now(), 'last_seen_at' => now()]));
    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $ana->id, 'stage' => 'new', 'origin' => 'manual']));
    $rows = [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Estado' => 'Cotizado', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Estado' => 'Ganado', 'Fecha' => '02/10/2026'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Estado' => 'Cotizado', 'Fecha' => '02/11/2026'],
    ];
    $steps = importSteps($this, importDraft($this, $rows));

    expect(outcomes($steps))->toBe([2 => 'completed', 3 => 'created', 4 => 'created'])
        ->and([$steps[2]->lead?->id, $steps[2]->contact?->id, $steps[3]->contact?->id, $steps[4]->contact?->id])->toBe([$lead->id, $ana->id, $ana->id, $luis->id])
        ->and(outcomes(importSteps($this, importDraft($this, $rows, change: fn (Choices $c) => $c->existing = Choices::KEEP))))->toBe([2 => 'kept', 3 => 'created', 4 => 'created']);
});

it('el nombre que alguien se puso en WhatsApp no lo vuelve otra persona, pero un nombre de verdad distinto sí', function () {
    leadsContact($this, ['first_name' => 'Anita ♥', 'last_name' => null, 'name_source' => 'whatsapp_profile', 'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')]);
    leadsContact($this, ['first_name' => 'Pedro', 'last_name' => 'Gil', 'email' => 'pedro@ejemplo.co', 'phone' => '+576011112233', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+576011112233')]);
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Correo' => 'ana.ruiz@ejemplo.co', 'Estado' => 'Nuevo'],
        ['Nombre' => 'Marta León', 'Celular' => '6011112233', 'Correo' => 'marta@ejemplo.co', 'Estado' => 'Nuevo'],
    ]));

    expect($steps[2]->contact)->not->toBeNull()->and($steps[3]->contact)->toBeNull()->and($steps[3]->problems)->toBe(['Ese teléfono ya es de otra persona: aquí no se guardó.']);
});

it('completa los negocios sin teléfono con el archivo de contactos, y no adivina entre dos que se llaman igual', function () {
    $import = importDraft($this, [
        ['ID' => '1', 'Nombre del negocio' => 'Portón', 'Contacto' => 'Ana Ruiz', 'Etapa' => 'Nuevo'],
        ['ID' => '2', 'Nombre del negocio' => 'Reja', 'Contacto' => 'Luis Díaz', 'Etapa' => 'Nuevo'],
        ['ID' => '3', 'Nombre del negocio' => 'Puerta', 'Contacto' => 'Nadie Conocido', 'Etapa' => 'Nuevo'],
    ], 'kommo', people: [
        ['Nombre' => 'Ana', 'Apellido' => 'Ruiz', 'Teléfono' => '3001234567', 'Correo' => 'ana@ejemplo.co'],
        ['Nombre' => 'Luis', 'Apellido' => 'Díaz', 'Teléfono' => '3109876543', 'Correo' => ''],
        ['Nombre' => 'Luis', 'Apellido' => 'Díaz', 'Teléfono' => '3118887766', 'Correo' => ''],
        ['Nombre' => 'Sin', 'Apellido' => 'Negocio', 'Teléfono' => '3155554433', 'Correo' => ''],
    ]);
    $steps = importSteps($this, $import);

    expect(outcomes($steps))->toBe([2 => 'created', 3 => 'rejected', 4 => 'rejected'])->and($steps[2]->row->person->phones)->toBe(['+573001234567'])
        ->and($steps[3]->problems)->toBe(['En el archivo de contactos hay varias personas que se llaman así: no supimos cuál es. Escribe su teléfono en esta fila.'])
        ->and($steps[4]->problems)->toBe(['No trae un teléfono ni un correo que sirva: no habría cómo contactar a esta persona.']);
});

it('una fila que solo trae el nombre es de la única persona del archivo que se llama así', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Producto' => 'Portón', 'Estado' => 'Ganado', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'ana ruíz', 'Celular' => '', 'Producto' => 'Reja', 'Estado' => 'Ganado', 'Fecha' => '15/11/2026'],
        ['Nombre' => 'Ana', 'Celular' => '', 'Producto' => 'Reja', 'Estado' => 'Ganado', 'Fecha' => '15/11/2026'],
    ]));

    expect(outcomes($steps))->toBe([2 => 'created', 3 => 'created', 4 => 'rejected'])->and($steps[3]->who)->toBe($steps[2]->who);
});

it('una etapa que nadie emparejó entra en la primera y lo dice; una que se eligió no traer no entra, salvo lo ya ganado', function () {
    $rows = [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Etapa' => 'Rara', 'Estado' => 'Abierto', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Etapa' => 'Basura', 'Estado' => 'Abierto', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Etapa' => 'Basura', 'Estado' => 'Ganado', 'Fecha' => '02/11/2026', 'Fecha de cierre' => '05/11/2026'],
    ];
    $import = importDraft($this, $rows, change: function (Choices $c): void {
        $c->stages = array_map(fn (array $s) => $s['name'] === 'Basura' ? ['to' => Choices::SKIP] + $s : $s, $c->stages);
    });
    $steps = importSteps($this, $import);
    expect(outcomes($steps))->toBe([2 => 'created', 3 => 'skipped', 4 => 'created'])->and($steps[4]->state)->toBe('won');

    // Alguien quitó del embudo la etapa elegida mientras tanto.
    leadsRun($this, fn () => $import->forceFill(['choices' => ['stages' => [['pipeline' => '', 'name' => 'Rara', 'to' => 'ya_no_esta']]] + $import->choices])->save());
    expect(importSteps($this, $import)[2])->stage->toBe('new')->problems->toBe(['La etapa «Rara» no quedó emparejada: la venta entró en «Nuevo».']);
});

it('un próximo paso que ya pasó no se le pone a nadie; el de hoy queda para dentro de una hora', function () {
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Estado' => 'Nuevo', 'Próximo paso' => 'Llamar', 'Próximo contacto' => '02/01/2027'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Estado' => 'Nuevo', 'Próximo paso' => 'Llamar', 'Próximo contacto' => '20/01/2025'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Estado' => 'Nuevo', 'Próximo paso' => 'Llamar', 'Próximo contacto' => '24/12/2026'],
        ['Nombre' => 'Eva Mora', 'Celular' => '3202223344', 'Estado' => 'Ganado', 'Próximo paso' => 'Llamar', 'Próximo contacto' => '02/01/2027'],
        ['Nombre' => 'Rosa Paz', 'Celular' => '3203334455', 'Estado' => 'Nuevo', 'Próximo paso' => 'Llamar', 'Próximo contacto' => ''],
    ]));

    expect(array_map(fn (Step $s) => [$s->next, $s->nextAt?->toIso8601String()], $steps))->toBe([
        2 => ['Llamar', '2027-01-02T14:00:00+00:00'], 3 => [null, null], 4 => ['Llamar', '2026-12-24T16:00:00+00:00'], 5 => [null, null], 6 => ['Llamar', null],
    ]);
});

it('pasa el valor a la moneda del negocio con la tasa de ese día y, sin tasa, lo deja escrito', function () {
    importRates(['2026-11-01' => 4000, '2026-12-20' => 4200]);
    $steps = importSteps($this, importDraft($this, [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Estado' => 'Nuevo', 'Valor' => '1000', 'Moneda' => 'USD', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Estado' => 'Ganado', 'Valor' => '1000', 'Moneda' => 'USD', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Estado' => 'Ganado', 'Valor' => '1000', 'Moneda' => 'USD', 'Fecha' => '15/05/2020'],
        ['Nombre' => 'Eva Mora', 'Celular' => '3202223344', 'Estado' => 'Nuevo', 'Valor' => '900.000', 'Moneda' => 'COP', 'Fecha' => '15/05/2020'],
    ]));

    expect(array_map(fn (Step $s) => $s->row->value, $steps))->toBe([2 => '4200000.00', 3 => '4000000.00', 4 => null, 5 => '900000.00'])
        ->and($steps[4]->row->original)->toBe('USD 1.000')->and($steps[4]->problems)->toContain('El valor venía en USD y no tenemos la tasa de ese día: quedó escrito en la nota.');
});
