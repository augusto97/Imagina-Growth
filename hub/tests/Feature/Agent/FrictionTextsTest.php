<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionReplies;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;

/*
 * Las piezas de texto de «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6): cuándo dos personas preguntan lo mismo y cuándo el
 * equipo respondió lo mismo. Ante la duda, no junta.
 */
it('junta la misma pregunta dicha de otra forma y no mezcla dos asuntos', function (string $a, string $b, bool $same) {
    expect(FrictionWords::same($a, $b))->toBe($same)->and(FrictionWords::same($b, $a))->toBe($same);
})->with([
    ['tiempo de entrega', '¿Cuánto se demora el envío?', true],
    ['tiempo de entrega', 'entrega tiempo a Cali', true],
    ['Varios clientes preguntan cuánto se demora la entrega. ¿Qué les digo?', '¿Cuánto se demora el envío?', true],
    ['tus tiempos de entrega', 'los tiempos de entrega', true],
    ['¿Tienen parqueadero?', 'parqueadero', true],
    ['¿Dan garantía?', 'garantía', true],
    ['costo del envío', '¿Cuánto vale el domicilio?', true],
    ['costo del envío', '¿Cuánto se demora el envío?', false],
    ['envíos a Cali', 'costo envío Cali', false],
    ['¿Hacen envíos?', '¿Hacen envíos gratis?', false],
    ['¿Tienen parqueadero?', '¿Tienen baño?', false],
    ['¿Venden pintura roja?', '¿Venden pintura azul?', false],
    ['', 'garantía', false],
    ['Hola, buenas tardes', 'Quisiera información', false],
]);

it('sabe si el equipo dijo lo mismo', function (string $a, string $b, bool $same) {
    expect(FrictionReplies::same($a, $b))->toBe($same)->and(FrictionReplies::same($b, $a))->toBe($same);
})->with([
    ['De 3 a 5 días hábiles', 'Se demora de 3 a 5 días hábiles.', true],
    ['Entre 3 y 5 días hábiles.', '3 a 5 dias', true],
    ['$ 15.000', '15.000 pesos', true],
    ['El envío cuesta 15 mil', '$15.000', true],
    ['Sí, hacemos envíos a todo el país.', 'Hacemos envíos a todo el país', true],
    ['De 3 a 5 días', 'De 3 a 5 horas', false],
    ['Son 8 días hábiles', 'De 3 a 5 días hábiles', false],
    ['Hay 10 % de descuento', 'Hay 10 cupos', false],
    ['Sí, claro', 'No, por ahora no', false],
    ['Sí hacemos envíos', 'No hacemos envíos', false],
    ['Enviamos por Servientrega', 'Enviamos por Interrapidísimo', false],
    ['Cuesta $15.000 a Bogotá y $22.000 al resto', 'Cuesta $15.000', false],
]);

it('de lo que escribió el equipo queda solo lo que responde', function (array $messages, string $answer) {
    expect(FrictionReplies::answerIn($messages))->toBe($answer);
})->with([
    [['Hola [nombre], se demora de 3 a 5 días hábiles'], 'Se demora de 3 a 5 días hábiles.'],
    [['Hola [nombre]! 😊', '¿Para qué ciudad es?', 'Entre 3 y 5 días hábiles.'], 'Entre 3 y 5 días hábiles.'],
    [['Buenas tardes, con mucho gusto. Sí señora, hacemos envíos a todo el país'], 'Sí señora, hacemos envíos a todo el país.'],
    [['Déjame reviso con bodega y te aviso'], ''],
    [['Ya te confirmo', 'Te confirmo: son 3 días'], 'Te confirmo: son 3 días.'],
    [['Te cuento que sí hacemos envíos a todo el país'], 'Te cuento que sí hacemos envíos a todo el país.'],
    [['Un momento por favor'], ''],
    // Lo que habla de esa persona no se le dice a otra.
    [['Listo [nombre], te escribo al [teléfono]'], ''],
    [[], ''],
]);

it('sin que la IA lo diga, reconoce lo que le sirve a cualquiera', function (string $reply, bool $answers) {
    expect(FrictionReplies::answers($reply, '¿Cuánto se demora el envío?'))->toBe($answers);
})->with([['De 3 a 5 días hábiles.', true], ['Depende de la demora de la transportadora.', true], ['Tu pedido sale mañana, son 2 días.', false], ['Con gusto te atiendo por aquí.', false], ['', false]]);

/** La respuesta que sugiere una pregunta con lo que respondió el equipo. */
function frictionSuggestion(array $replies, string $origin = 'friction', ?string $had = null): ?string
{
    $question = (new AgentQuestion)->forceFill(['origin' => $origin, 'proposed_answer' => $had, 'context' => ['replies' => array_map(fn (string $t, int $i) => ['turn' => 't'.$i, 'text' => $t], $replies, array_keys($replies))]]);
    $question->suggestFromReplies();

    return $question->proposed_answer;
}

it('propone la respuesta del equipo solo si es una', function () {
    expect(FrictionReplies::groups(['De 3 a 5 días.', 'Se demora de 3 a 5 días hábiles.', '3 a 5 días']))->toBe([['text' => 'Se demora de 3 a 5 días hábiles.', 'times' => 3]]);
    $two = FrictionReplies::groups(['Son 8 días.', 'De 3 a 5 días.', '3 a 5 días hábiles']);
    expect(array_column($two, 'times'))->toBe([2, 1])->and($two[1]['text'])->toBe('Son 8 días.');

    expect(frictionSuggestion(['De 3 a 5 días.', 'Se demora de 3 a 5 días hábiles.']))->toBe('Se demora de 3 a 5 días hábiles.')
        ->and(frictionSuggestion(['Son 8 días.', 'De 3 a 5 días.']))->toBeNull()->and(frictionSuggestion([]))->toBeNull()
        // La que ya traía la pregunta se queda mientras el equipo no diga otra cosa en unos chats y otra en otros.
        ->and(frictionSuggestion(['De 3 a 5 días.'], 'ai', 'Entre 3 y 5 días.'))->toBe('Entre 3 y 5 días.')
        ->and(frictionSuggestion(['De 3 a 5 días.', 'Son 8 días.'], 'ai', 'Entre 3 y 5 días.'))->toBeNull();
});
