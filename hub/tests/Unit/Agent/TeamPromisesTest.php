<?php

use App\Domain\Intelligence\Ai\Agent\Support\TeamPromises;

/*
 * Reconocer una promesa de volver a escribir (0.87.0, docs/diseno/agente-pregunta-equipo.md §2.2): si nadie quedó avisado, el
 * cliente se queda esperando. Y no confundirla con un dato que ya se da, una pregunta o algo que depende del cliente.
 */

it('reconoce una promesa de confirmar o de volver a escribir', function (string $reply) {
    expect(TeamPromises::later($reply))->toBeTrue();
})->with([
    'Déjame confirmarlo con el equipo y te cuento por aquí.',
    'Lo confirmo con el equipo y te aviso.',
    'Voy a preguntarle al equipo y ya te digo.',
    'Ya lo consulto con la sede y te escribo.',
    'Permíteme verificar con mis compañeros y te confirmo.',
    'Sí hacemos envíos a Cali. Lo del horario de la sede norte lo consulto con el equipo y te cuento por aquí.',
    'En un momento te confirmo.',
    'Te aviso por aquí apenas tenga la respuesta.',
    'Te confirmo mañana desde las 8:00 a. m.',
    'Lo reviso y te escribo.',
    'Le confirmo por este medio.',
    'Ya le pregunté al equipo; te aviso apenas me contesten.',
    'Te cuento en cuanto lo sepa.',
    'Mañana desde las 8:00 a. m. te confirmo.',
    'Con gusto. *Ya te confirmo*',
    'Te aviso cuando vuelva a llegar.',
]);

it('no confunde con una promesa lo que ya se contesta, lo que se pregunta o lo que depende del cliente', function (string $reply) {
    expect(TeamPromises::later($reply))->toBeFalse();
})->with([
    'Te confirmo que sí hay talla 38.',
    'Te cuento: el envío cuesta $12.000.',
    '¿Quieres que lo confirme con el equipo?',
    '¿Te confirmo la cita?',
    'Mándame la foto del producto y te confirmo.',
    'Dime tu talla y te cuento qué hay.',
    'Cuando hagas el pago, envíame el comprobante y te confirmo.',
    'Te confirmo tu cita para mañana a las 3:00 p. m.',
    'En un momento te llegan las fotos.',
    'Ahora te cuento cómo funciona: primero eliges el servicio.',
    'El equipo lo verifica y te confirma.',
    'Puedes revisar tu pedido con el número de guía.',
    'Si prefieres, lo consulto con el equipo.',
    'Tu cita quedó para mañana. Te esperamos en la sede norte.',
    'Ya te confirmo tu pedido: dos camisetas talla M.',
    'Para confirmar tu cita con el doctor, elige una hora.',
    'Ya revisé tu pedido en la tienda y va en camino.',
]);

it('sabe qué da por cierto una promesa y qué va a preguntar', function (string $reply, string $asserted) {
    expect(TeamPromises::asserted($reply))->toBe($asserted);
})->with([
    ['Sí hacemos envíos a Cali. Déjame confirmar con el equipo si quedan en la sede norte y te cuento por aquí.', 'Sí hacemos envíos a Cali. Déjame confirmar con el equipo .'],
    ['Quedan 3 en la sede norte.', 'Quedan 3 en la sede norte.'],
    ['Lo consulto con el equipo: cuántas unidades quedan, y te cuento por aquí.', 'Lo consulto con el equipo: , y te cuento por aquí.'],
    // Este sí lo da por cierto, aunque prometa confirmarlo.
    ['Sí quedan, te lo confirmo con el equipo y te cuento por aquí.', 'Sí quedan, te lo confirmo con el equipo y te cuento por aquí.'],
]);

it('separa lo que promete de lo demás', function () {
    expect(TeamPromises::said('Sí hacemos envíos a Cali. Lo del horario lo confirmo con el equipo y te cuento por aquí. ¿Algo más?'))
        ->toBe('Lo del horario lo confirmo con el equipo y te cuento por aquí.')
        ->and(TeamPromises::said('Quedan 3 en la sede norte.'))->toBe('');
});
