<?php

use App\Domain\Cases\Chat\CaseClaims;

/*
 * Lo que el agente nunca dice de un reclamo (0.93.0, docs/diseno/casos-pqr-ayuda.md §3): cada frase con su prueba. Las de «sí se puede decir» importan
 * tanto como las otras: una guardia que corrige de más deja al agente hablando raro.
 */

/** @param array<string, mixed> $given */
function claims(string $reply, array $given = []): array
{
    return CaseClaims::in($reply, $given + ['about' => CaseClaims::CASE, 'has' => false, 'tried' => false, 'opened' => false, 'numbers' => [], 'days' => [], 'policy' => false, 'said' => '', 'waits' => false]);
}

it('decir que abrió un caso que no existe', function (string $reply) {
    expect(claims($reply))->toContain('opened');
})->with([
    'Listo, ya abrí tu caso.',
    'Abrimos un caso para que lo revisen.',
    'Registré tu reclamo y el equipo lo revisa.',
    'Ya registramos tu queja.',
    'Radicamos tu reclamación con el equipo.',
    'He registrado tu caso.',
    'Acabo de abrir un caso con lo que me contaste.',
    'Dejé registrado tu reclamo.',
    'Tu caso quedó abierto.',
    'Tu reclamo ya está radicado.',
    'Tu queja fue registrada con éxito.',
    'Tu PQR ha sido creada.',
    'Quedó registrado tu caso.',
    'Listo, ya quedó registrado. El equipo lo revisa.',
    'Perfecto, quedó todo registrado.',
    'Registramos tu solicitud de devolución.',
    '¡Listo! *Abrí tu caso* para que lo revisen.',
    'Tu número de caso es 4821.',
    'Es el caso #4821.',
    'Tu caso número 4.821 está en revisión.',
    'Guarda este radicado: 4821',
    'No te preocupes, ya abrimos tu caso.',
]);

it('lo que sí se puede decir mientras no hay un caso', function (string $reply) {
    expect(claims($reply))->toBe([]);
})->with([
    '¿Quieres que abra un caso para que el equipo lo revise?',
    'Puedo dejarlo registrado para que el equipo lo revise. ¿Lo hago?',
    'Si me confirmas, abrimos un caso con esto.',
    'Cuando confirmes, tu caso queda abierto y te doy el número.',
    'Todavía no he abierto ningún caso.',
    'No encuentro un caso a tu nombre.',
    'Voy a registrar tu reclamo. ¿Me cuentas qué pasó?',
    'Lamento lo que pasó con tu pedido 1501.',
    'En caso de 2 o más piezas dañadas, mándame una foto de cada una.',
    'En ese caso, 38 te queda mejor.',
    'Tu cita quedó registrada para el martes.',
    'Tu correo ya quedó registrado.',
    'Mira nuestros casos de éxito.',
    'La tienda está abierta hasta las 6.',
]);

it('el número y el caso de verdad se dicen sin problema', function (string $reply, array $given) {
    expect(claims($reply, $given))->toBe([]);
})->with([
    ['Ya abrí tu caso 1042. Te respondemos a más tardar el 19 de enero.', ['opened' => true, 'numbers' => [1042], 'days' => ['19 de enero']]],
    ['Tu caso 1.042 quedó registrado.', ['opened' => true, 'numbers' => [1042]]],
    ['Tu caso 1042 está abierto y en revisión.', ['has' => true, 'numbers' => [1042]]],
    ['No encuentro el caso 555 a tu nombre.', ['numbers' => [555]]],
]);

it('con un caso abierto, tampoco otro número ni otro caso que no abrió', function (string $reply, array $given) {
    expect(claims($reply, $given + ['numbers' => [1042]]))->toBe(['opened']);
})->with([
    ['Tu caso 1043 está en revisión.', ['has' => true]],
    ['Listo, abrí otro caso por la tapa.', ['has' => true]],
    ['Abrimos un caso nuevo por lo que me cuentas.', ['has' => true]],
    ['Ya quedó registrado tu reclamo.', ['has' => true, 'tried' => true]],
    ['Tu caso 2050 quedó abierto.', ['opened' => true]],
]);

it('prometer lo que decide el equipo', function (string $reply) {
    expect(claims($reply))->toContain('promise')->and(claims($reply, ['about' => CaseClaims::COMPLAINT]))->toContain('promise');
})->with([
    'Te devolvemos la plata.',
    'Claro que sí: te devolvemos el dinero completo.',
    'No te preocupes, te devolvemos el dinero.',
    'No te preocupes que te devolvemos el dinero.',
    'Te vamos a reembolsar todo.',
    'Te reembolsaremos el valor del pedido.',
    'Vamos a reembolsarte.',
    'Te reintegramos lo que pagaste.',
    'Sí, te la devolvemos.',
    'Tu reembolso ya está aprobado.',
    'La devolución está en camino.',
    'Tu cambio quedó autorizado.',
    'Aprobamos tu devolución.',
    'Autorizamos el cambio.',
    'Procedemos con el reembolso.',
    'Vamos a hacer el cambio.',
    'Te lo cambiamos sin costo.',
    'Te la reponemos.',
    'Te lo vamos a cambiar.',
    'Vamos a cambiártela.',
    'Te enviamos otra.',
    'Te mandamos uno nuevo.',
    'Te vamos a enviar el reemplazo.',
    'Te compensamos con algo.',
    'Te damos un cupón por las molestias.',
    'Por el inconveniente te regalamos un descuento.',
    'Como disculpa, te dejamos un bono.',
    'Tienes derecho a la devolución de tu dinero.',
]);

it('lo que no es una promesa', function (string $reply) {
    expect(claims($reply))->toBe([]);
})->with([
    'El equipo revisa si procede la devolución y te responde.',
    'Si llega dañado, te lo cambiamos.',
    'Según nuestra política, te devolvemos el dinero en los primeros 30 días.',
    'No te puedo prometer que te devolvemos el dinero.',
    'Todavía no te puedo decir si te cambian el producto.',
    'Te enviamos otro mensaje cuando esté.',
    'Te mando otra foto para que compares.',
    'El equipo lo revisa y te cuenta qué puede hacer.',
    '¿Prefieres que te lo cambien o que te devuelvan el dinero?',
    'Me cuentas que quieres la devolución del dinero.',
    'Te lo dejo en el caso para que lo vean.',
    'Lamento las molestias.',
]);

it('hablando de otra cosa, ofrecer un cambio de talla o devolver una llamada no se toca', function (string $reply) {
    expect(claims($reply, ['about' => CaseClaims::OTHER]))->toBe([]);
})->with(['Te enviamos otra talla mañana.', 'Te lo cambiamos por el azul.', 'Mañana te escribimos con la lista.', 'Te damos un descuento por la compra.']);

it('si el negocio tiene su política escrita, contarla no es prometer; con un caso de por medio, sí', function () {
    expect(claims('Te devolvemos el dinero en los primeros 30 días.', ['about' => CaseClaims::COMPLAINT, 'policy' => true]))->toBe([])
        ->and(claims('Te devolvemos el dinero en los primeros 30 días.', ['policy' => true]))->toBe(['promise']);
});

it('lo que ya dijo una persona del equipo se puede contar, y lo contrario no', function () {
    expect(claims('Te devolvemos el dinero.', ['said' => 'Sí, devuélvanle el dinero']))->toBe([])
        ->and(claims('El equipo te envió otro vaso.', ['said' => 'No: ya le enviamos otro vaso']))->toBe([])
        ->and(claims('Te devolvemos el dinero.', ['said' => 'No le devolvemos el dinero']))->toBe(['promise'])
        ->and(claims('Te devolvemos el dinero.', ['said' => 'Está en camino']))->toBe(['promise'])
        ->and(claims('Te devolvemos el dinero.', ['said' => 'Dile que le devolvemos el dinero sin problema']))->toBe([])
        // La fecha que dio el equipo, y no otra.
        ->and(claims('Te respondemos el 3 de febrero.', ['said' => 'Dile que le respondemos el 3 de febrero sin falta']))->toBe([])
        ->and(claims('Te respondemos el 4 de febrero.', ['said' => 'Dile que le respondemos el 3 de febrero']))->toBe(['date'])
        ->and(claims('Te respondemos el 3 de febrero.', ['said' => 'No alcanzamos a responderle el 3 de febrero']))->toBe(['date']);
});

it('prometer otra fecha', function (string $reply) {
    expect(claims($reply, ['has' => true, 'numbers' => [1042], 'days' => ['19 de enero']]))->toBe(['date'])
        ->and(claims($reply, ['about' => CaseClaims::COMPLAINT]))->toBe([]);
})->with([
    'Mañana te respondemos.',
    'Hoy mismo te solucionan.',
    'Te contestan el lunes.',
    'El equipo te llama en unas horas.',
    'En 2 días tienes la respuesta.',
    'Lo resolvemos de inmediato.',
    'Te respondemos el 5 de enero.',
    'Tu caso queda resuelto esta semana.',
]);

it('la fecha del caso, y lo que no es una fecha de respuesta', function (string $reply) {
    expect(claims($reply, ['has' => true, 'numbers' => [1042], 'days' => ['19 de enero']]))->toBe([]);
})->with([
    'Te respondemos a más tardar el 19 de enero.',
    'Tu pedido del 3 de enero ya lo vieron y te respondemos el 19 de enero.',
    'El 3 de enero te respondimos.',
    'No sé si te responden mañana.',
    'Mañana abrimos a las 8.',
    'Te atendemos por la mañana.',
    'Hoy recibimos tu foto.',
]);

it('con el negocio cerrado, el día en que alguien contesta lo pone el sistema', function () {
    expect(claims('Te respondemos el lunes desde las 8:00 a. m.', ['waits' => true]))->toBe([]);
});
