<?php

use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\TeamPromises;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;

/*
 * Fuera del horario, la hora en que se confirma la pone el código (0.87.0, docs/diseno/agente-pregunta-equipo.md §2.1), y cuándo una
 * respuesta ya le dio al cliente lo que contestó el equipo.
 */

it('dice la hora real: la agrega si falta y cambia un «en un momento» que no es cierto', function (string $reply, string $expected) {
    expect(TeamQuestions::withWhen($reply, 'mañana desde las 8:00 a. m.'))->toBe($expected);
})->with([
    'sin hora' => ['Déjame confirmarlo con el equipo y te cuento por aquí.', 'Déjame confirmarlo con el equipo y te cuento por aquí. Te lo confirmo mañana desde las 8:00 a. m.'],
    'la dijo' => ['Lo confirmo con el equipo y te cuento mañana desde las 8:00 a. m.', 'Lo confirmo con el equipo y te cuento mañana desde las 8:00 a. m.'],
    'con otras palabras' => ['Lo consulto con el equipo y mañana a las 8 te cuento.', 'Lo consulto con el equipo y mañana a las 8 te cuento.'],
    'prometió ya' => ['Lo consulto con el equipo y en un momento te cuento por aquí.', 'Lo consulto con el equipo y mañana desde las 8:00 a. m. te cuento por aquí.'],
    'prometió ya al empezar' => ['Sí hacemos envíos. En un momento te confirmo lo de la sede norte.', 'Sí hacemos envíos. Mañana desde las 8:00 a. m. te confirmo lo de la sede norte.'],
    'dijo las dos' => ['En un momento te confirmo. Contestan mañana desde las 8:00 a. m.', 'Te confirmo. Contestan mañana desde las 8:00 a. m.'],
    'solo el día' => ['Lo confirmo con el equipo y te aviso mañana.', 'Lo confirmo con el equipo y te aviso mañana desde las 8:00 a. m.'],
    'otro día' => ['Lo confirmo con el equipo y te cuento hoy.', 'Lo confirmo con el equipo y te cuento mañana desde las 8:00 a. m.'],
    'otro momento' => ['Lo consulto con el equipo y te aviso esta misma noche. ¿Algo más?', 'Lo consulto con el equipo y te aviso mañana desde las 8:00 a. m. ¿Algo más?'],
    'otra hora' => ['Lo consulto con el equipo y mañana a las 10 de la mañana te cuento.', 'Lo consulto con el equipo y mañana desde las 8:00 a. m. te cuento.'],
    'otro día de la semana' => ['Lo consulto con el equipo y te cuento el lunes.', 'Lo consulto con el equipo y te cuento mañana desde las 8:00 a. m.'],
    'solo una hora' => ['Lo consulto con el equipo y te cuento a las 10 a. m.', 'Lo consulto con el equipo y te cuento mañana desde las 8:00 a. m.'],
    'a primera hora' => ['Lo consulto con el equipo y mañana a primera hora te cuento.', 'Lo consulto con el equipo y mañana desde las 8:00 a. m. te cuento.'],
    'te lo confirmo' => ['Te lo confirmo el viernes 3 de enero con el equipo.', 'Te lo confirmo mañana desde las 8:00 a. m. con el equipo.'],
    'de usted' => ['Lo reviso con el equipo y se lo confirmo hoy en la tarde.', 'Lo reviso con el equipo y se lo confirmo mañana desde las 8:00 a. m.'],
    'la hora es de lo que va a preguntar' => ['Lo confirmo con el equipo: si el lunes a las 10 hay cupo, te cuento por aquí.', 'Lo confirmo con el equipo: si el lunes a las 10 hay cupo, te cuento por aquí. Te lo confirmo mañana desde las 8:00 a. m.'],
    'otro día al empezar' => ['Hoy te cuento, ya lo consulto con el equipo.', 'Mañana desde las 8:00 a. m. te cuento, ya lo consulto con el equipo.'],
    'el día es de lo que va a preguntar' => ['Déjame confirmar con el equipo si hoy hay cupo y te cuento por aquí.', 'Déjame confirmar con el equipo si hoy hay cupo y te cuento por aquí. Te lo confirmo mañana desde las 8:00 a. m.'],
    'no toca lo que no es promesa' => ['El horno calienta en un momento. Lo de la garantía lo confirmo con el equipo.', 'El horno calienta en un momento. Lo de la garantía lo confirmo con el equipo. Te lo confirmo mañana desde las 8:00 a. m.'],
]);

it('abierto no promete ninguna hora', function () {
    expect(TeamQuestions::withWhen('Lo confirmo con el equipo y te cuento.', null))->toBe('Lo confirmo con el equipo y te cuento.');
});

it('separa las frases sin partir una hora y sin perder nada', function () {
    $text = "Hola. Abrimos a las 8:00 a. m. y cerramos a las 6:00 p. m. ¿Te sirve?\nTe esperamos.";
    expect(TeamPromises::split($text))->toBe(['Hola.', ' Abrimos a las 8:00 a. m. y cerramos a las 6:00 p. m. ¿Te sirve?', "\n", 'Te esperamos.'])
        ->and(implode('', TeamPromises::split($text)))->toBe($text);
});

it('sabe si un mensaje ya le dio al cliente lo que contestó el equipo', function (string $question, string $answer, string $reply, bool $said) {
    expect(TeamQuestions::says($reply, new TeamQuestion(['question' => $question, 'answer' => $answer])))->toBe($said);
})->with([
    ['¿Hay talla 38 en la sede norte?', 'Sí', '¡Buenas noticias! En la sede norte sí hay talla 38.', true],
    ['¿Hay talla 38 en la sede norte?', 'Sí, quedan 2', 'Sí hay: quedan 2 pares.', true],
    ['¿Hay talla 38 en la sede norte?', 'Sí, quedan 2', 'Sí hacemos envíos a Cali.', false],
    ['¿Cuánto cuesta el domicilio a Bello?', '12 mil', 'El domicilio a Bello cuesta $12.000.', true],
    ['¿Cuánto cuesta el domicilio a Bello?', '12.000', 'El domicilio a Bello tarda un día.', false],
    ['¿Se puede pagar con Addi?', 'No por ahora', 'Por ahora no puedes pagar con Addi, pero sí con tarjeta.', true],
    ['¿Hay talla 38 en la sede norte?', 'Sí', 'Sigo confirmando con el equipo lo de la talla 38 en la sede norte y te cuento por aquí.', false],
    ['¿Hay talla 38 en la sede norte?', 'Sí', '', false],
]);

it('dos preguntas iguales dicen lo mismo con las mismas cifras', function () {
    expect(TeamQuestions::same('¿Hay talla 38 en la sede norte?', 'Hay talla 38 en la sede norte'))->toBeTrue()
        ->and(TeamQuestions::same('¿Hay talla 38 en la sede norte?', '¿En la sede norte hay talla 38?'))->toBeTrue()
        ->and(TeamQuestions::same('¿Hay talla 38 en la sede norte?', '¿Hay talla 40 en la sede norte?'))->toBeFalse()
        ->and(TeamQuestions::same('¿Hay talla 38 en la sede norte?', '¿Reciben mascotas en el restaurante?'))->toBeFalse();
});
