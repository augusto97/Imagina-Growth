<?php

use App\Domain\Intelligence\Ai\Agent\Orders\OrderCheckTimes;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderState;
use Carbon\CarbonImmutable;

/*
 * «Te confirmo y vuelvo» (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): qué es una novedad para quien espera algo de su pedido,
 * cómo se dice, si alguien ya se lo contó y a qué horas se mira.
 */

function orderState(string $status, bool $paid = true, ?string $shipment = null, array $guides = [], array $more = []): OrderState
{
    return new OrderState(...['number' => '10683', 'status' => $status, 'label' => ['processing' => 'Procesando', 'completed' => 'Completado', 'on-hold' => 'En espera', 'empacado' => 'Empacado'][$status] ?? ucfirst($status),
        'paid' => $paid, 'shipment' => $shipment, 'guides' => $guides, ...$more]);
}

it('sabe cuándo hay una novedad de lo que la persona espera', function (string $waiting, OrderState $before, OrderState $now, ?string $kind) {
    expect($now->news($waiting, $before->seen()))->toBe($kind);
})->with([
    'sigue igual' => ['shipment', orderState('processing'), orderState('processing'), null],
    'salió, por el estado del envío' => ['shipment', orderState('processing'), orderState('processing', shipment: 'shipped', guides: ['SV1']), 'shipped'],
    'ya va en camino' => ['shipment', orderState('processing'), orderState('processing', shipment: 'in_transit', guides: ['SV1']), 'shipped'],
    'ya tiene guía y todavía no sale' => ['shipment', orderState('processing'), orderState('processing', shipment: 'created', guides: ['SV1']), 'guide'],
    'sigue en camino' => ['shipment', orderState('processing', shipment: 'shipped', guides: ['SV1']), orderState('processing', shipment: 'in_transit', guides: ['SV1']), null],
    'pasó a reparto' => ['shipment', orderState('processing', shipment: 'in_transit', guides: ['SV1']), orderState('processing', shipment: 'out_for_delivery', guides: ['SV1']), 'out_for_delivery'],
    'lo entregaron' => ['shipment', orderState('processing', shipment: 'shipped', guides: ['SV1']), orderState('completed', shipment: 'delivered', guides: ['SV1']), 'delivered'],
    'el envío tuvo un problema' => ['shipment', orderState('processing', shipment: 'shipped', guides: ['SV1']), orderState('processing', shipment: 'exception', guides: ['SV1']), 'exception'],
    'espera el envío y entró el pago: todavía no es lo que espera' => ['shipment', orderState('pending', false), orderState('processing'), null],
    'espera el envío y la tienda lo completó' => ['shipment', orderState('processing'), orderState('completed'), 'status'],
    'entró el pago' => ['payment', orderState('pending', false), orderState('processing'), 'paid'],
    'pasó a espera de la transferencia: no es el pago' => ['payment', orderState('pending', false), orderState('on-hold', false), null],
    'espera el pago y ya salió (contra entrega)' => ['payment', orderState('processing', false), orderState('processing', false, 'shipped', ['SV1']), 'shipped'],
    'cualquier cambio' => ['status', orderState('processing'), orderState('empacado'), 'status'],
    'cualquier cambio: entró el pago' => ['status', orderState('pending', false), orderState('processing'), 'paid'],
    'cualquier cambio: salió' => ['status', orderState('processing'), orderState('completed', shipment: 'shipped', guides: ['SV1']), 'shipped'],
    'lo cancelaron' => ['shipment', orderState('processing'), orderState('cancelled', false), 'cancelled'],
    'lo reembolsaron' => ['payment', orderState('on-hold', false), orderState('refunded', false), 'refunded'],
    'el pago no pasó' => ['payment', orderState('pending', false), orderState('failed', false), 'failed'],
    'ya estaba cancelado' => ['status', orderState('cancelled', false), orderState('cancelled', false), null],
    'lo borraron de la tienda' => ['status', orderState('processing'), orderState('trash', false), 'gone'],
]);

it('sabe si lo que la persona espera ya pasó, para no prometer de más', function (string $waiting, OrderState $now, ?string $already) {
    expect($now->already($waiting))->toBe($already);
})->with([
    ['shipment', orderState('processing'), null],
    ['shipment', orderState('processing', shipment: 'shipped', guides: ['SV1']), null], // falta que llegue
    ['shipment', orderState('completed', shipment: 'delivered', guides: ['SV1']), 'delivered'],
    ['payment', orderState('pending', false), null],
    ['payment', orderState('processing'), 'paid'],
    ['status', orderState('processing'), null],
    ['status', orderState('cancelled', false), 'cancelled'],
]);

it('lo dice con los datos de la tienda, sin la IA, y se lo resume al equipo', function (string $kind, OrderState $state, string $text, string $brief) {
    $news = new OrderNews($kind, $state, CarbonImmutable::now());
    expect($news->text())->toBe($text)->and($news->brief())->toBe($brief);
})->with([
    ['shipped', orderState('processing', shipment: 'shipped', guides: ['SV1'], more: ['carrier' => 'Servientrega', 'guide' => 'SV1', 'page' => 'https://growth.test/envio/abc']),
        'Tu pedido 10683 ya salió. Va con Servientrega, guía SV1. Síguelo aquí: https://growth.test/envio/abc', 'ya salió (guía SV1 de Servientrega)'],
    ['shipped', orderState('processing', shipment: 'in_transit'), 'Tu pedido 10683 ya va en camino.', 'ya va en camino'],
    ['guide', orderState('processing', shipment: 'created', guides: ['SV1'], more: ['guide' => 'SV1']), 'Tu pedido 10683 ya tiene guía: SV1.', 'ya tiene guía (guía SV1)'],
    ['delivered', orderState('completed', shipment: 'delivered'), 'Tu pedido 10683 aparece como entregado.', 'aparece como entregado'],
    ['paid', orderState('processing'), 'Ya aparece el pago de tu pedido 10683. Ahora está en «Procesando».', 'ya aparece el pago'],
    ['status', orderState('empacado'), 'Tu pedido 10683 ahora está en «Empacado».', 'ahora está en «Empacado»'],
    ['cancelled', orderState('cancelled', false), 'Tu pedido 10683 aparece cancelado. ¿Quieres que lo revise una persona del equipo?', 'aparece cancelado'],
    ['exception', orderState('processing', shipment: 'exception', more: ['detail' => 'Dirección incompleta']), 'El envío de tu pedido 10683 tiene una novedad: Dirección incompleta. ¿Quieres que lo revise una persona del equipo?',
        'el envío tiene una novedad: Dirección incompleta'],
]);

it('reconoce si alguien ya se lo contó, sin confundirlo con una promesa', function (string $kind, string $text, bool $said) {
    $state = orderState('processing', shipment: 'shipped', guides: ['SV1'], more: ['guide' => 'SV1']);
    expect((new OrderNews($kind, $state, CarbonImmutable::now()))->saidIn($text))->toBe($said);
})->with([
    ['shipped', '¡Hola, Ana! Tu pedido 10683 ya salió con Servientrega.', true],
    ['shipped', 'Sí, ya salió tu pedido', true],
    ['shipped', 'Tu pedido fue despachado hoy. Guía: SV1', true],
    ['shipped', 'Te aviso apenas tu pedido sea despachado.', false],
    ['shipped', 'Tu pedido 10683 todavía no ha salido.', false],
    ['shipped', 'Gracias por tu compra. Cuando salga te mandamos la guía.', false],
    ['shipped', 'El horario es de 8 a 6.', false],
    ['delivered', 'Tu pedido ya salió y va en camino.', false],
    ['delivered', 'Tu pedido fue entregado.', true],
    ['paid', 'Recibimos tu pago, gracias.', true],
    ['paid', 'Todavía no aparece tu pago.', false],
    ['paid', 'Tu pedido ya salió.', false],
    ['cancelled', 'Tu pedido 10683 quedó cancelado.', true],
    ['failed', 'El pago no pasó: el banco lo rechazó.', true],
    // En la duda, no: es peor que nadie se lo cuente.
    ['shipped', 'Los pedidos son despachados el mismo día.', false],
    ['shipped', 'Enviamos a todo el país y lo enviamos mañana.', false],
    ['shipped', 'Ya te enviamos la guía de tallas.', false],
    ['shipped', 'Tu pedido será despachado mañana.', false],
    ['shipped', '¿Ya salió tu pedido?', false],
    ['shipped', 'No te preocupes, ya salió.', true],
    ['paid', 'Recibimos pagos con tarjeta y Nequi.', false],
    ['paid', 'Tu pago será confirmado por el equipo.', false],
    ['paid', 'Listo, ya aparece tu pago.', true],
    ['paid', 'Tu pedido ya está pagado.', true],
    ['cancelled', 'Los pedidos cancelados se reembolsan en 5 días.', false],
    ['exception', '¿Tienes algún problema con tu pedido?', false],
    ['exception', 'El envío tiene una novedad: la dirección está incompleta.', true],
]);

it('sabe si un mensaje habla de ese pedido aunque no diga qué pasó', function (string $text, bool $mentions, bool $names) {
    $news = new OrderNews('shipped', orderState('processing', shipment: 'shipped', more: ['number' => '2026-0154']), CarbonImmutable::now());
    expect($news->mentionedIn($text))->toBe($mentions)->and($news->names($text))->toBe($names);
})->with([['El 2026-0154 va rumbo a tu casa', true, true], ['Tu pedido va rumbo a tu casa', true, false], ['Abrimos a las 8.', false, false], ['El 12026-01540 es otro', false, false]]);

it('mira a las 2 y a las 8 horas, y la última vez de día y antes de que se cierren las 24 horas', function (string $promised, array $looks) {
    $at = CarbonImmutable::parse($promised, 'America/Bogota');
    $times = array_map(fn (int $n) => OrderCheckTimes::look($n, $at, $at->addDay(), 'America/Bogota')?->setTimezone('America/Bogota')->format('d H:i'), [0, 1, 2, 3]);
    expect($times)->toBe([...$looks, null]);
})->with([
    'a media mañana' => ['2026-12-22 10:00', ['22 12:00', '22 18:00', '23 07:00']], // las 20 horas caen a las 6 a. m.
    'por la tarde' => ['2026-12-22 15:00', ['22 17:00', '22 23:00', '23 11:00']],
    'de madrugada' => ['2026-12-22 01:00', ['22 03:00', '22 09:00', '22 20:30']], // a las 9 p. m. ya es de noche y a las 7 a. m. la ventana se cerró
    'temprano' => ['2026-12-22 07:10', ['22 09:10', '22 15:10', '22 20:30']], // a las 7 a. m. quedarían 10 minutos
    'justo alcanza' => ['2026-12-22 07:30', ['22 09:30', '22 15:30', '23 07:00']],
]);

it('sin las 24 horas de Meta, la última vez es de día', function () {
    $at = CarbonImmutable::parse('2026-12-22 03:00', 'America/Bogota');
    expect(OrderCheckTimes::look(2, $at, null, 'America/Bogota')->setTimezone('America/Bogota')->format('d H:i'))->toBe('23 07:00');
});

it('de día es de 7 a. m. a 9 p. m. donde vive la persona', function (string $at, bool $day) {
    expect(OrderCheckTimes::isDay(CarbonImmutable::parse($at, 'America/Bogota'), 'America/Bogota'))->toBe($day);
})->with([['2026-12-22 06:59', false], ['2026-12-22 07:00', true], ['2026-12-22 20:59', true], ['2026-12-22 21:00', false]]);
