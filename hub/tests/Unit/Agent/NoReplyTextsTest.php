<?php

declare(strict_types=1);

use App\Domain\Intelligence\Ai\Agent\Silence\ChatRound;
use App\Domain\Intelligence\Ai\Agent\Silence\Farewell;
use App\Domain\Intelligence\Ai\Agent\Silence\MachineTalk;
use App\Domain\Intelligence\Ai\Agent\Silence\NoReply;
use App\Domain\Messaging\Models\Message;

// Lo que decide el código sin preguntarle a la IA (0.96.2): ante la duda, null, y lo lee ella.

test('reconoce una cortesía y no la confunde con algo que espera respuesta', function (string $text, ?string $kind) {
    expect(Farewell::of($text))->toBe($kind);
})->with([
    ['Gracias', 'bye'], ['Muchas gracias!!', 'bye'], ['Graciassss 🙏', 'bye'], ['mil gracias por todo', 'bye'], ['Muchas gracias por tu ayuda, feliz tarde', 'bye'],
    ['Chao', 'bye'], ['Hasta luego, que tenga buen día', 'bye'], ['Igualmente, bendiciones', 'bye'], ['No, gracias', 'ack'], ['Que tengas un lindo fin de semana', 'bye'],
    ['jajaja', 'bye'], ['😂😂😂', 'bye'], ['❤️', 'bye'], ['Muy amable, gracias', 'bye'], ['De nada', 'bye'], ['Con gusto', 'bye'], ['A ti', 'bye'], ['Igual para ti', 'bye'], ['Feliz navidad', 'bye'],
    ['ok', 'ack'], ['Okkk gracias', 'ack'], ['listo, muchas gracias', 'ack'], ['Dale', 'ack'], ['sí, gracias', 'ack'], ['👍', 'ack'], ['Perfecto 👌', 'ack'], ['Gracias 👍', 'ack'],
    ['Buenas noches', 'greeting'], ['Buenos días', 'greeting'], ['Buenas noches, gracias', 'bye'],
    // Dicen algo: los lee la IA.
    ['Gracias, ¿y cuánto vale?', null], ['gracias y el envio', null], ['Ok mañana paso', null], ['Hola', null], ['Buenas', null], ['aló', null], ['no', null], ['sí', null], ['No está bien', null],
    ['Gracias por nada 😡', null], ['👎', null], ['😢', null], ['🤔', null], ['Gracias, son 2', null], ['talla M', null], ['Bogotá', null], ['Listo, ya pagué', null], ['quiero otro', null],
    ['ok https://tienda.co/camisa', null], ['', null], ['por favor', null], ['todo', null], ['Gracias, pero no me llegó', null], ['que bueno, y tienen en negro', null],
]);

test('reconoce cuándo el negocio ya se despidió', function (string $text, bool $closes) {
    expect(Farewell::closes($text))->toBe($closes);
})->with([
    ['¡Con gusto! Que tengas un lindo día.', true], ['Aquí estamos para lo que necesites.', true], ['Cualquier duda, me escribes.', true], ['¡Hasta luego! 👋', true], ['Gracias a ti por escribirnos.', true],
    ['¿Te ayudo con algo más? Que tengas buen día.', false], ['El envío a Cali cuesta $12.000.', false], ['Tu pedido sale mañana.', false],
]);

test('un mensaje que dice que es automático se reconoce; quien lo pregunta o trabaja de asistente, no', function (string $text, bool $automatic) {
    expect(MachineTalk::announces($text))->toBe($automatic);
})->with([
    ['Hola. Este es un mensaje automático, por favor no responder.', true], ['Respuesta automática: en este momento no estamos disponibles.', true], ['No respondas a este mensaje. Tu cita es mañana.', true],
    ['Este número no recibe mensajes, llámanos al fijo.', true], ['Este chat es solo informativo.', true], ['No respondas a este número, escríbeme al otro', false],
    ['¿Este es un mensaje automático?', false], ['Hola, soy asistente virtual y quiero ofrecerte mis servicios', false], ['Quiero un mensaje automático para mis clientes', false], ['No responden en este chat', false],
    ['me llegó una respuesta automática de ustedes', false],
]);

test('lo que el modelo decide se lee aunque lo adorne, y nunca le llega a una persona', function (string $text, ?string $reason, string $left) {
    expect(NoReply::read($text))->toBe($reason)->and(NoReply::strip($text))->toBe($left);
})->with([
    ['SIN_RESPUESTA', NoReply::OVER, ''], ['«SIN_RESPUESTA».', NoReply::OVER, ''], ['ES_UN_BOT', NoReply::AUTOMATIC, ''], ['¡Con gusto! SIN_RESPUESTA', NoReply::OVER, '¡Con gusto!'],
    ['Nos quedamos sin respuesta de la transportadora.', null, 'Nos quedamos sin respuesta de la transportadora.'],
]);

/*
 * 0.96.3: si una persona del equipo tiene que contestarlo. `$who`: `person`, `ai` o `auto` (una campaña o una automatización).
 */
test('sabe cuándo lo que llegó no le deja nada por hacer a nadie', function (string $who, string $said, string $now, bool $settled) {
    $message = function (string $direction, string $text, array $more = []): Message {
        $m = new Message;
        $m->forceFill(['direction' => $direction, 'source_type' => 'inbox', 'payload' => ['type' => 'text', 'text' => $text], 'created_at' => now(), ...$more]);

        return $m;
    };
    $out = $message('out', $said, ['person' => [], 'ai' => ['idempotency_key' => 'agent:1'], 'auto' => ['source_type' => 'flow']][$who]);

    expect(Farewell::settled([new ChatRound([$message('in', $now)], [$out])]))->toBe($settled);
})->with([
    ['person', 'Tu pedido sale mañana.', 'Gracias', true], ['person', 'Tu pedido sale mañana.', 'Ok, gracias', true], ['person', 'Tu pedido sale mañana.', 'Listo mil gracias, bendiciones', true],
    ['person', 'Tu pedido sale mañana.', 'Ok', false], ['ai', 'Tu pedido sale mañana.', 'Ok', true], ['auto', 'Tu pedido va en camino.', '👍', true], ['auto', 'Te avisamos cuando llegue.', 'Gracias', true],
    ['person', 'Ya te confirmo.', 'Gracias', false], ['person', 'Un momento por favor', 'ok gracias', false], ['person', 'Voy a revisar en bodega', 'Gracias', false], ['ai', 'Te envío la lista en un rato.', 'Gracias', false],
    ['person', 'Listo. Cualquier cosa te confirmo por aquí.', 'Gracias', true], ['person', 'Si quieres te lo mando hoy', 'Listo, gracias', false], ['person', 'Escríbeme «listo» cuando pagues.', 'Listo, gracias', false],
    ['person', '¿Te lo envío hoy?', 'Gracias', false], ['ai', '¿Te lo envío hoy?', 'Dale', false], ['person', '¿Tienes alguna otra duda?', 'No, gracias', true], ['person', '¿Algo más?', 'no', true],
    ['person', '¿Algo más?', 'Sí, el azul', false], ['person', '¿Algo más?', 'no, pero me falta el recibo', false], ['person', '¿Quieres algo más económico?', 'no', false], ['person', '¿Te sirve? ¿Algo más?', 'Gracias', false],
    ['person', 'Tu pedido sale mañana.', 'Gracias, espero el dato', false], ['person', 'Tu pedido sale mañana.', 'Gracias por nada 😡', false], ['person', '¡Que descanses!', 'Buenas noches', false], ['person', '¡Feliz noche!', 'Buenas noches', true],
]);
