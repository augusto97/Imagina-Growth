<?php

use App\Domain\Intelligence\Ai\Agent\Sheets\SheetGuess;

/*
 * Lo que se propone para cada columna, por su título (0.90.0): qué se puede decir empieza por lo que es seguro de decir, y al anotar la app
 * llena lo que ya sabe.
 */

it('propone por cuál se busca y cuáles se pueden decir; lo que es del negocio, o no se conoce, queda sin marcar', function (string $title, ?string $guess) {
    expect(SheetGuess::lookup($title))->toBe($guess);
})->with([
    ['Producto', 'name'], ['NOMBRE DEL ARTÍCULO', 'name'], ['Servicio', 'name'], ['Plato', 'name'], ['Ref.', 'code'], ['CÓDIGO', 'code'], ['SKU', 'code'],
    ['Precio', 'say'], ['Precio con IVA', 'say'], ['Existencias', 'say'], ['Horario', 'say'], ['Valor del producto', 'say'],
    ['Costo', 'private'], ['Precio de costo', 'private'], ['Precio mayorista', 'private'], ['Proveedor', 'private'], ['Margen %', 'private'], ['Notas internas', 'private'], ['Teléfono del cliente', 'private'], ['Precio mínimo', 'private'],
    ['Alfa', null], ['X1', null], ['', null],
]);

it('una fila se nombra como la llamaría un cliente: por el nombre y no por la referencia', function (array $titles, int $at) {
    expect(SheetGuess::naming($titles))->toBe($at);
})->with([
    [['Ref.', 'Producto'], 1], [['Producto', 'Ref.'], 0], [['SKU', 'Alfa'], 1], [['Alfa', 'Servicio'], 1], [['Código', 'SKU'], 0], [['Alfa'], 0], [[], 0],
]);

it('al anotar, la app pone lo que ya sabe y el agente pregunta lo demás', function (string $title, ?string $source, string $type = 'string') {
    expect(SheetGuess::append($title)['source'])->toBe($source)->and(SheetGuess::append($title)['type'])->toBe($type);
})->with([
    ['Fecha', 'date'], ['Fecha y hora', 'date'], ['Cliente', 'name'], ['Nombre', 'name'], ['Celular', 'phone'], ['WhatsApp', 'phone'], ['Correo electrónico', 'email'], ['Enlace del chat', 'chat'], ['No. de pedido', 'code'],
    ['Producto', 'field'], ['Dirección', 'field'], ['Motivo del reclamo', 'field'], ['Cantidad', 'field', 'integer'], ['Fecha de entrega', 'field', 'date'], ['Observaciones', 'field'],
    // Lo llena el negocio, o es una cifra que el agente no debe inventar.
    ['Estado', null], ['Total', null], ['Precio', null], ['Responsable', null], ['Número de guía', null], ['', null],
]);
