<?php

use App\Domain\Agency\Rollout\PieceMerge;
use App\Domain\Agency\Rollout\PieceParts;
use App\Domain\Agency\Rollout\PieceWords;
use App\Domain\Agency\Rollout\TemplateUnits;

/*
 * Qué cambia, en palabras (0.94.0, docs/diseno/para-la-agencia.md §2): cada tipo de pieza tiene sus frases y las escribe el código comparando las dos
 * versiones. Una clave técnica no sale nunca. Y qué entra cuando el cliente también la cambió, parte por parte.
 */

/**
 * Un recorrido en una línea, paso tras paso: `['cupon' => ['coupon', [...]], 'aviso' => ['send_whatsapp', [], ['body' => 'Hola']]]`.
 *
 * @param  array<string, array{0: string, 1?: array<string, mixed>, 2?: array<string, mixed>}>  $steps
 * @param  array<string, mixed>  $item
 * @return array<string, mixed>
 */
function agrWdFlow(array $steps, array $item = [], ?array $edges = null): array
{
    $nodes = [['id' => 'inicio', 'type' => 'trigger', 'config' => []]];
    $line = $templates = [];
    $last = 'inicio';
    foreach ($steps as $id => $step) {
        $config = $step[1] ?? [];
        if (isset($step[2])) {
            $templates['t-'.$id] = ['name' => 'Mensaje '.$id, 'channel' => $step[0] === 'send_email' ? 'email' : 'whatsapp', 'category' => 'marketing', 'body_text' => $step[2]['body'] ?? null, 'body_html' => null] + $step[2];
            $config['template_id'] = ['$ref' => 'template', 'key' => 't-'.$id, 'form' => 'public'];
        }
        $nodes[] = ['id' => $id, 'type' => $step[0], 'config' => $config];
        $line[] = ['from' => $last, 'to' => $id];
        $last = $id;
    }

    return ['format' => 'igr.portable/1', 'kind' => 'flow', 'name' => 'Carrito abandonado', 'segments' => ['s1' => ['name' => 'Compradores fieles', 'definition' => ['op' => 'and', 'conditions' => [['type' => 'purchase', 'field' => 'orders_count', 'operator' => 'gte', 'value' => 3]]]]],
        'templates' => $templates, 'item' => $item + ['description' => null, 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned'], 'goal' => ['event' => 'order.paid'], 'reentry_policy' => ['mode' => 'once'], 'graph' => ['nodes' => $nodes, 'edges' => $edges ?? $line]]];
}

/** @return list<string> */
function agrWdSay(array $from, array $to): array
{
    $rows = PieceWords::rows($from, $to);
    foreach ([...array_column($rows, 'text'), ...PieceWords::summary($rows, 50)] as $text) {
        // Ni una clave, ni una marca del paquete, ni un texto sin traducir.
        expect($text)->not->toMatch('/[a-z]_[a-z]|agency_rollout|\$|[{}]|:[a-z]/')->and(preg_match('/^(Se agregan?|Cambian?|Se quitan?) /u', $text))->toBe(1);
    }

    return array_column($rows, 'text');
}

it('una automatización: dice qué mensaje, qué espera y qué cupón, en el orden en que pasan', function () {
    $wait = fn (int $hours): array => ['wait', ['duration' => ['value' => $hours, 'unit' => 'hours']]];
    $from = agrWdFlow(['e1' => $wait(1), 'm1' => ['send_whatsapp', [], ['body' => 'Dejaste algo en tu carrito']], 'e2' => $wait(24), 'c1' => ['coupon', ['kind' => 'percent', 'amount' => '10']], 'm2' => ['send_email', [], ['subject' => 'Tu carrito', 'body_html' => '<p>Te esperamos</p>']]]);
    $to = agrWdFlow(['e1' => $wait(2), 'm1' => ['send_whatsapp', [], ['body' => 'Dejaste algo pendiente']], 'e2' => $wait(24), 'm2' => ['send_email', [], ['subject' => '¿Lo guardamos?', 'body_html' => '<p>Te esperamos</p>']], 'm3' => ['send_whatsapp', [], ['body' => 'Última vuelta']]],
        ['goal' => ['event' => 'order.created'], 'description' => 'Tres mensajes']);
    expect(agrWdSay($from, $to))->toBe(['Cambia la meta', 'Cambia la espera antes del mensaje 1', 'Cambia el texto del mensaje 1 (WhatsApp)', 'Cambia el asunto del mensaje 2 (correo)', 'Se quita el cupón del mensaje 2', 'Se agrega el mensaje 3 (WhatsApp)', 'Se agrega la descripción']);

    $rows = collect(PieceWords::rows($from, $to))->keyBy('text');
    expect($rows['Cambia el texto del mensaje 1 (WhatsApp)'])->toMatchArray(['show' => 'text', 'before' => 'Dejaste algo en tu carrito', 'after' => 'Dejaste algo pendiente'])
        ->and($rows['Se agrega el mensaje 3 (WhatsApp)'])->toMatchArray(['show' => 'text', 'change' => 'added', 'before' => null, 'after' => 'Última vuelta'])
        ->and($rows['Cambia la espera antes del mensaje 1'])->toMatchArray(['show' => 'step'])->and($rows['Cambia la espera antes del mensaje 1']['after']['config']['duration']['value'])->toBe(2);
    // Solo se movió en la pantalla o cambió de orden en la lista: nada que decir.
    $same = $from;
    $same['item']['graph']['nodes'] = array_reverse($same['item']['graph']['nodes']);
    $same['item']['graph']['nodes'][0]['position'] = ['x' => 5, 'y' => 9];
    expect(PieceWords::rows($from, $same))->toBe([])->and(PieceWords::line([]))->toBe('No cambia nada');
});

it('un paso que mira un grupo lo dice por su nombre, no por la marca del paquete', function () {
    $ask = fn (string $operator): array => ['q' => ['condition', ['definition' => ['op' => 'and', 'conditions' => [['type' => 'segment', 'operator' => $operator, 'segment_id' => ['$ref' => 'segment', 'key' => 's1', 'form' => 'public']]]]]]];
    $row = PieceWords::rows(agrWdFlow($ask('in')), agrWdFlow($ask('not_in')))[0];
    expect($row)->toMatchArray(['text' => 'Cambia una pregunta', 'show' => 'step'])->and(json_encode([$row['before'], $row['after']]))->not->toContain('$');
    $start = PieceWords::rows(agrWdFlow([]), agrWdFlow([], ['trigger' => ['type' => 'segment', 'segment_id' => ['$ref' => 'segment', 'key' => 's1', 'form' => 'public'], 'on' => 'entered']]))[0];
    expect($start)->toMatchArray(['text' => 'Cambia cuándo empieza', 'show' => 'trigger'])->and($start['after']['segment_id'])->toBe('Compradores fieles');
});

it('el agente: el saludo por su nombre, las preguntas contadas y lo que no conoce, sin claves', function () {
    $agent = fn (array $settings, array $knowledge = [], array $procedures = []): array => ['format' => 'igr.portable/1', 'kind' => 'agent', 'name' => 'Agente', 'item' => ['settings' => $settings, 'knowledge' => $knowledge, 'procedures' => $procedures, 'agents' => []]];
    $faq = fn (string $q, string $a): array => ['kind' => 'faq', 'title' => $q, 'question' => $q, 'body' => $a];
    $steps = ['key' => 'cambios', 'name' => 'Cambios', 'trigger' => 'Quiere cambiar algo', 'steps' => '1. Pide el número.', 'status' => 'active'];
    $from = $agent(['personality' => ['greeting' => 'Hola', 'style' => 'warm'], 'skills' => ['cart' => true, 'orders' => true], 'instruction_sections' => [['key' => 'envios', 'title' => 'Envíos', 'body' => 'Pide la ciudad.']]], [$faq('¿Hacen envíos?', 'Sí')], [$steps]);
    $to = $agent(['personality' => ['greeting' => 'Hola, ¿en qué te ayudo?', 'style' => 'warm'], 'skills' => ['cart' => false, 'orders' => false], 'algo_nuevo' => 'x', 'instruction_sections' => [['key' => 'envios', 'title' => 'Envíos', 'body' => 'Pide la ciudad y el barrio.']]],
        [$faq('¿Hacen envíos?', 'Sí'), $faq('¿Hacen cambios?', 'Hasta 30 días'), $faq('¿Dónde están?', 'En el centro'), $faq('¿Dan factura?', 'Sí')], [['steps' => '1. Pide el número y una foto.'] + $steps]);
    expect(agrWdSay($from, $to))->toContain('Cambia el saludo', 'Cambia lo que puede hacer', 'Cambia un ajuste', 'Cambia la sección «Envíos» de las instrucciones', 'Cambia el procedimiento «Cambios»', 'Se agrega la pregunta «¿Hacen cambios?»')
        // «Lo que puede hacer» cambió en dos cosas y se dice una vez.
        ->and(array_count_values(agrWdSay($from, $to))['Cambia lo que puede hacer'])->toBe(1)->and(PieceWords::summary(PieceWords::rows($from, $to), 20))->toContain('Se agregan 3 preguntas frecuentes')
        ->and(PieceWords::summary(PieceWords::rows($from, $to), 3))->toHaveCount(3)->and(PieceWords::summary(PieceWords::rows($from, $to), 3)[2])->toBe('y 4 cambios más');
    $one = $agent(['personality' => ['greeting' => 'Hola', 'style' => 'warm']], [$faq('¿Hacen envíos?', 'Sí')]);
    expect(PieceWords::summary(PieceWords::rows($agent(['personality' => ['greeting' => 'Hola', 'style' => 'warm']]), $one)))->toBe(['Se agrega 1 pregunta frecuente']);
});

it('un grupo, un mensaje, un popup y una campaña también tienen sus frases', function () {
    $segment = fn (array $conditions, string $op = 'and'): array => ['format' => 'igr.portable/1', 'kind' => 'segment', 'name' => 'Fieles', 'item' => ['definition' => ['op' => $op, 'conditions' => $conditions]]];
    $orders = fn (int $n): array => ['type' => 'purchase', 'field' => 'orders_count', 'operator' => 'gte', 'value' => $n];
    $city = ['type' => 'attribute', 'field' => 'city', 'operator' => 'eq', 'value' => 'Cali'];
    expect(agrWdSay($segment([$orders(3)]), $segment([$orders(5), $city], 'or')))->toBe(['Cambia si se cumplen todas las condiciones o alguna', 'Cambia una condición', 'Se agrega una condición'])
        ->and(PieceWords::rows($segment([$orders(3)]), $segment([$orders(5)]))[0])->toMatchArray(['show' => 'rule', 'before' => $orders(3), 'after' => $orders(5)]);

    $mail = fn (array $over): array => ['format' => 'igr.portable/1', 'kind' => 'template', 'name' => 'Aviso', 'item' => $over + ['channel' => 'email', 'category' => 'marketing', 'subject' => 'Novedades', 'body_html' => '<p>Hola</p>']];
    expect(agrWdSay($mail([]), $mail(['subject' => 'Lo nuevo', 'body_html' => '<p>Hola de nuevo</p>'])))->toEqualCanonicalizing(['Cambia el asunto', 'Cambia el texto'])
        ->and(collect(PieceWords::rows($mail([]), $mail(['body_html' => '<p>Hola de nuevo</p>'])))->firstWhere('text', 'Cambia el texto'))->toMatchArray(['before' => 'Hola', 'after' => 'Hola de nuevo']);

    $popup = fn (array $content, int $seconds, string $color): array => ['format' => 'igr.portable/1', 'kind' => 'widget', 'name' => 'Club', 'item' => ['kind' => 'popup', 'priority' => 100, 'content' => $content, 'design' => ['accent' => $color], 'targeting' => ['trigger' => ['type' => 'time', 'value' => $seconds]]]];
    expect(agrWdSay($popup(['title' => 'Únete', 'cosa_rara' => 'a'], 5, '#111111'), $popup(['title' => 'Entra al club', 'cosa_rara' => 'b'], 9, '#222222')))->toEqualCanonicalizing(['Cambia cuándo y a quién le sale', 'Cambia el título', 'Cambia un texto', 'Cambia el diseño']);

    $campaign = fn (string $mode, string $subject): array => ['format' => 'igr.portable/1', 'kind' => 'campaign', 'name' => 'Novedades', 'templates' => ['t1' => ['channel' => 'email', 'subject' => $subject, 'body_html' => '<p>Hola</p>']], 'item' => ['channel' => 'email', 'send_mode' => $mode, 'template_id' => ['$ref' => 'template', 'key' => 't1', 'form' => 'raw']]];
    expect(agrWdSay($campaign('now', 'Uno'), $campaign('best_time', 'Dos')))->toBe(['Cambia cómo se envía', 'Cambia el asunto']);
});

it('un kit resume pieza por pieza: «Cambia el mensaje 2» no dice de cuál', function () {
    $wait = fn (int $hours): array => agrWdFlow(['e1' => ['wait', ['duration' => ['value' => $hours, 'unit' => 'hours']]], 'm1' => ['send_whatsapp', [], ['body' => 'Hola']]]);
    $named = fn (array $b, string $name): array => ['name' => $name] + $b;
    $two = $wait(2);
    $two['templates']['t-m1']['body_text'] = 'Hola otra vez';
    $rows = TemplateUnits::rows(['flow:a' => $named($wait(1), 'Carrito abandonado'), 'flow:b' => $named($wait(1), 'Bienvenida'), 'flow:c' => $named($wait(1), 'Igual')], ['flow:a' => $named($two, 'Carrito abandonado'), 'flow:b' => $named($wait(5), 'Bienvenida'), 'flow:c' => $named($wait(1), 'Igual'), 'flow:d' => $named($wait(1), 'Pide reseñas')]);
    expect(TemplateUnits::summary($rows))->toBe(['Carrito abandonado: 2 cambios', 'Bienvenida: cambia la espera antes del mensaje 1', 'Se agrega «Pide reseñas»'])->and(TemplateUnits::summary($rows, 2))->toBe(['Carrito abandonado: 2 cambios', 'y 2 cambios más'])
        // De una sola pieza, sin repetir su nombre.
        ->and(TemplateUnits::summary(array_values(array_filter($rows, fn (array $r): bool => $r['unit'] === 'flow:b'))))->toBe(['Cambia la espera antes del mensaje 1']);
});

it('sumar: entra lo que solo cambió la agencia, lo suyo se queda y el recorrido sigue entero', function () {
    $wait = fn (int $hours): array => ['wait', ['duration' => ['value' => $hours, 'unit' => 'hours']]];
    $say = fn (string $text): array => ['send_whatsapp', [], ['body' => $text]];
    $plan = function (array $received, array $has, array $new, bool $replace = false): array {
        return PieceMerge::plan(PieceParts::hashes($received), PieceParts::hashes($received), $has, $new, $replace);
    };
    $base = agrWdFlow(['e1' => $wait(1), 'm1' => $say('Hola'), 'm2' => $say('Adiós')]);

    // Cada quien cambió lo suyo: los dos se quedan. En lo que cambiaron los dos, manda el cliente.
    $both = $plan($base, agrWdFlow(['e1' => $wait(3), 'm1' => $say('Hola'), 'm2' => $say('Chao')]), agrWdFlow(['e1' => $wait(5), 'm1' => $say('Buenas'), 'm2' => $say('Adiós')]));
    expect($both)->toMatchArray(['take' => ['message/m1/body'], 'kept' => ['step/e1']])->and($both['mine'])->toEqualCanonicalizing(['step/e1', 'message/m2/body']);
    // Poner la nueva: todo lo distinto.
    expect($plan($base, agrWdFlow(['e1' => $wait(3), 'm1' => $say('Hola'), 'm2' => $say('Chao')]), agrWdFlow(['e1' => $wait(5), 'm1' => $say('Buenas'), 'm2' => $say('Adiós')]), true)['take'])->toEqualCanonicalizing(['step/e1', 'message/m1/body', 'message/m2/body']);
    // La agencia quita un mensaje que el cliente había cambiado: no se le quita.
    $gone = $plan($base, agrWdFlow(['e1' => $wait(1), 'm1' => $say('Hola'), 'm2' => $say('Chao')]), agrWdFlow(['e1' => $wait(1), 'm1' => $say('Hola')]));
    expect($gone['take'])->toBe([])->and($gone['kept'])->toContain('step/m2');
    // La agencia agrega un paso al final y el cliente también: el de la agencia quedaría suelto, así que no entra.
    $end = $plan($base, agrWdFlow(['e1' => $wait(1), 'm1' => $say('Hola'), 'm2' => $say('Adiós'), 'suyo' => $say('Algo suyo')]), agrWdFlow(['e1' => $wait(1), 'm1' => $say('Hola'), 'm2' => $say('Adiós'), 'nuevo' => $say('Algo nuevo')]));
    expect(array_filter($end['take'], fn (string $p): bool => str_contains($p, 'nuevo')))->toBe([])->and($end['kept'])->toContain('step/nuevo');
    // Entre los dos caminos el recorrido daría vueltas sin parar: solo entran los textos.
    $edges = fn (array $pairs): array => array_map(fn (array $p): array => ['from' => $p[0], 'to' => $p[1]], $pairs);
    $steps = ['a' => $say('A'), 'b' => $say('B'), 'c' => $say('C')];
    $round = $plan(agrWdFlow($steps, [], $edges([['inicio', 'a'], ['a', 'b'], ['b', 'c']])), agrWdFlow($steps, [], $edges([['inicio', 'a'], ['a', 'c'], ['b', 'c'], ['c', 'b']])),
        agrWdFlow(['a' => $say('A nueva')] + $steps, [], $edges([['inicio', 'a'], ['a', 'b'], ['b', 'c'], ['c', 'a']])));
    expect($round['take'])->toBe(['message/a/body']);
});
