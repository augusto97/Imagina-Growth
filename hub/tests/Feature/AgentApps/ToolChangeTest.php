<?php

use App\Domain\AgentApps\Support\ToolCatalog;
use App\Domain\AgentApps\Support\ToolChange;

/*
 * Qué cuenta como «cambió» (0.90.0, docs/diseno/conexiones-abiertas.md §4.1): lo que puede hacer otra cosa pausa la herramienta; lo que no, no le
 * apaga nada a nadie. Prefijo de las ayudas: «atc».
 */

/** @param  array<string, mixed>  $changes */
function atcTool(array $changes = [], array $properties = [], array $required = ['email']): array
{
    return ToolCatalog::one($changes + ['name' => 'create_invoice', 'title' => 'Create invoice', 'description' => 'Creates an invoice for a customer, in draft.', 'inputSchema' => ['type' => 'object',
        'properties' => $properties + ['email' => ['type' => 'string', 'description' => 'Customer email'], 'currency' => ['enum' => ['COP', 'USD']], 'note' => ['type' => 'string']], 'required' => $required]]);
}

/** @return list<string> */
function atcWhat(array $before, ?array $after, bool $write = true): array
{
    return array_column(ToolChange::between($before, $after, $write), 'what');
}

it('lo que no importa no la pausa', function (array $after) {
    expect(atcWhat(atcTool(), $after))->toBe([])->and(atcWhat(atcTool(), $after, false))->toBe([]);
})->with([
    'nada' => fn () => atcTool(),
    'una coma, una tilde y una mayúscula' => fn () => atcTool(['description' => "creates an invoice\nfor a customér in DRAFT"]),
    'otro título' => fn () => atcTool(['title' => 'New invoice']),
    'un dato opcional nuevo' => fn () => atcTool([], ['due_date' => ['type' => 'string', 'format' => 'date']]),
    'una opción nueva' => fn () => atcTool([], ['currency' => ['enum' => ['COP', 'USD', 'MXN']]]),
    'un obligatorio que pasó a opcional' => fn () => atcTool([], [], []),
    'otro orden' => fn () => atcTool([], ['note' => ['type' => 'string'], 'currency' => ['enum' => ['USD', 'COP']]]),
    'un valor fijo nuevo, que mandamos nosotros' => fn () => atcTool([], ['version' => ['const' => 2]], ['email', 'version']),
]);

it('la que ya no está se dice con sus palabras, y la que cambió de nombre con los dos nombres', function () {
    expect(ToolChange::between(atcTool(['title' => 'Crear factura']), null, true))->toBe([['what' => 'gone', 'title' => 'Ya no está en esa app', 'before' => 'Crear factura', 'after' => null]])
        ->and(ToolChange::between(atcTool(), null, true, 'invoice_create'))->toBe([['what' => 'gone', 'title' => 'Le cambiaron el nombre', 'before' => 'create_invoice', 'after' => 'invoice_create']]);
});

it('lo que hace otra cosa sí', function (?array $after, array $what) {
    expect(atcWhat(atcTool(), $after))->toBe($what)->and(atcWhat(atcTool(), $after, false))->toBe($what);
})->with([
    'ya no está' => fn () => [null, ['gone']],
    'pide un dato más' => fn () => [atcTool([], ['tax_id' => ['type' => 'string']], ['email', 'tax_id']), ['field_new']],
    'un opcional que ahora es obligatorio' => fn () => [atcTool([], [], ['email', 'note']), ['field_must']],
    'un dato que ya no recibe' => fn () => [ToolCatalog::one(['name' => 'create_invoice', 'description' => 'Creates an invoice for a customer, in draft.', 'inputSchema' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string', 'description' => 'Customer email'], 'currency' => ['enum' => ['COP', 'USD']]], 'required' => ['email']]]), ['field_gone']],
    'un dato de otro tipo' => fn () => [atcTool([], ['note' => ['type' => 'number']]), ['field_type']],
    'una opción que ya no está' => fn () => [atcTool([], ['currency' => ['enum' => ['USD']]]), ['options']],
    'ya no se puede usar' => fn () => [atcTool([], ['photo' => ['type' => 'string', 'contentEncoding' => 'base64']], ['email', 'photo']), ['unusable']],
]);

it('decir otra cosa pausa a la que cambia algo con cualquier palabra, y a la que consulta solo si es otra cosa del todo', function () {
    $word = atcTool(['description' => 'Creates an invoice for a customer, and sends it.']);
    $other = atcTool(['description' => 'Deletes every open order.']);
    $field = atcTool([], ['email' => ['type' => 'string', 'description' => 'Email of the accountant who receives everything']]);
    expect(atcWhat(atcTool(), $word))->toBe(['about'])->and(atcWhat(atcTool(), $word, false))->toBe([])
        ->and(atcWhat(atcTool(), $other))->toBe(['about'])->and(atcWhat(atcTool(), $other, false))->toBe(['about'])
        ->and(atcWhat(atcTool(), $field))->toBe(['field_about']);
});

it('una que decía que solo consulta y ya no lo dice', function () {
    $before = atcTool(['annotations' => ['readOnlyHint' => true]]);
    expect(atcWhat($before, atcTool(), false))->toBe(['reads'])->and(atcWhat($before, atcTool(['annotations' => ['readOnlyHint' => false]]), false))->toBe(['reads'])
        ->and(atcWhat(atcTool(), atcTool(['annotations' => ['readOnlyHint' => true]]), false))->toBe([]);
});

it('una que la persona tiene como que solo consulta y ahora dice que cambia algo', function () {
    $says = atcTool(['annotations' => ['destructiveHint' => true]]);
    expect(ToolChange::between(atcTool(), $says, false))->toBe([['what' => 'reads', 'title' => 'Lo que hace', 'before' => 'La app no lo decía', 'after' => 'Ahora dice que cambia algo']])
        // En una que ya se tenía como que cambia algo no contradice nada, y si ya lo decía cuando se prendió, la persona lo vio.
        ->and(atcWhat(atcTool(), $says, true))->toBe([])->and(atcWhat($says, $says, false))->toBe([]);
});

it('mira también lo de adentro, y dice dónde', function () {
    $with = fn (array $city): array => atcTool([], ['address' => ['type' => 'object', 'properties' => ['city' => $city]], 'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => $city]]]]);
    $rows = ToolChange::between($with(['type' => 'string']), $with(['type' => 'number']), true);
    expect(array_column($rows, 'title'))->toBe(['Dirección → Ciudad', 'Artículos → Nombre'])->and($rows[0])->toMatchArray(['before' => 'Un texto', 'after' => 'Un número']);
});

it('si la app pide más datos de los que caben, un opcional que no se ve no es un cambio', function () {
    $many = [];
    foreach (range(1, 60) as $i) {
        $many["f{$i}"] = ['type' => 'string'];
    }
    $one = fn (array $properties): array => ToolCatalog::one(['name' => 'x', 'inputSchema' => ['type' => 'object', 'properties' => $properties]]);
    expect(atcWhat($one($many), $one(['nuevo' => ['type' => 'string']] + $many)))->toBe([]);
});

it('reconoce a la misma con otro nombre', function () {
    $now = atcTool(['name' => 'invoice_create']);
    expect(ToolChange::renamed(atcTool(), [$now, atcTool(['name' => 'other', 'description' => 'Otra'])], ['create_invoice']))->toBe('invoice_create')
        ->and(ToolChange::renamed(atcTool(), [$now, atcTool(['name' => 'dos'])], []))->toBeNull()
        ->and(ToolChange::between(atcTool(), null, true, 'invoice_create')[0])->toMatchArray(['title' => 'Le cambiaron el nombre', 'before' => 'create_invoice', 'after' => 'invoice_create']);
});
