<?php

use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Close\LostWords;

/*
 * A qué motivo de la lista se parece un texto escrito a mano (0.92.0). Lo dicen palabras, no la IA; lo que habla de dos motivos queda sin proponer.
 */

it('reconoce los textos de siempre', function (string $text, ?string $key) {
    expect(LostWords::guess($text, LostReasons::from(null)))->toBe($key);
})->with([
    ['Muy caro', 'price'], ['precio alto', 'price'], ['Le pareció costoso', 'price'], ['se le salió del presupuesto', 'price'], ['no tiene plata', 'price'], ['No hay presupuesto', 'price'], ['Quería descuento', 'price'],
    ['Se fue con la competencia', 'competitor'], ['ya compró en otro lado', 'competitor'], ['YA LO CONSIGUIÓ', 'competitor'], ['contrató con otra agencia', 'competitor'], ['eligió otro proveedor', 'competitor'],
    ['No contestó', 'no_answer'], ['no volvió a contestar', 'no_answer'], ['No responde', 'no_answer'], ['nunca más... no me respondió', 'no_answer'], ['dejó de responder', 'no_answer'], ['Desapareció', 'no_answer'], ['Lo dejó en visto', 'no_answer'],
    ['más adelante', 'timing'], ['el próximo año', 'timing'], ['Por ahora no', 'timing'], ['lo va a pensar', 'timing'], ['todavía no se decide', 'timing'],
    ['No lo tenemos', 'not_offered'], ['agotado', 'not_offered'], ['buscaba otro modelo', 'not_offered'], ['no hay disponibilidad', 'not_offered'],
    ['Queda muy lejos', 'too_far'], ['vive en otra ciudad', 'too_far'], ['no hacemos envíos allá', 'too_far'], ['Fuera de cobertura', 'too_far'],
    // Dos motivos, ninguno, o lo contrario de lo que parece: lo decide una persona.
    ['muy caro y se fue con la competencia', null], ['Se mudó de país', null], ['no es caro', null], ['', null], ['...', null], ['Raro', null],
]);

it('un motivo propio se reconoce por las palabras de su nombre, y uno que se quitó no se propone', function () {
    $list = LostReasons::from(['on' => true, 'list' => [['key' => 'envio', 'label' => 'Precio del envío'], ['key' => 'price', 'label' => 'Es caro'], ['key' => 'too_far', 'label' => 'Estamos lejos', 'off' => true]]]);
    expect(LostWords::guess('el envío tiene un precio muy alto', $list))->toBe('envio')->and(LostWords::guess('muy caro', $list))->toBe('price')
        ->and(LostWords::guess('queda lejos', $list))->toBeNull()->and(LostWords::guess('ES CARO!', $list))->toBe('price');
});
