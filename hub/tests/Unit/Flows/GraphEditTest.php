<?php

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\MessagePath;

/*
 * Los cambios que propone la mejora de la semana (0.89.0): el recorrido de la persona se lee bien y lo que se agrega, cambia o quita queda
 * conectado, sin tocar lo demás ni encimar los pasos.
 */

/** @param array<string, array{0: string, 1?: array<string, mixed>}> $nodes */
function drawnGraph(array $nodes, array $edges, bool $placed = true): Graph
{
    $out = [];
    $y = 0;
    foreach ($nodes as $id => $node) {
        $out[] = ['id' => $id, 'type' => $node[0], 'config' => $node[1] ?? []] + ($placed ? ['position' => ['x' => 0, 'y' => $y]] : []);
        $y += 220;
    }

    return Graph::fromArray(['nodes' => $out, 'edges' => array_map(fn (array $e): array => ['from' => $e[0], 'to' => $e[1], 'branch' => $e[2] ?? null], $edges)]);
}

/** @return list<string> «a→b», «a:rama→b» */
function wires(Graph $graph): array
{
    $out = array_map(fn (array $e): string => $e['from'].($e['branch'] !== null ? ':'.$e['branch'] : '').'→'.$e['to'], $graph->edges);
    sort($out);

    return $out;
}

/** @return list<list<string>> */
function turns(Graph $graph): array
{
    return array_map(fn (array $turn): array => array_column($turn, 'id'), MessagePath::of($graph)?->turns() ?? []);
}

function libraryGraph(string $key): Graph
{
    return Graph::fromArray((array) (FlowLibrary::find($key)['graph'] ?? []));
}

it('un WhatsApp y el correo que sale si no lo acepta son el mismo intento', function () {
    expect(turns(libraryGraph('abandoned_checkout')))->toBe([['wa1', 'em1'], ['em2']])
        ->and(turns(libraryGraph('abandoned_cart')))->toBe([['wa1'], ['em1'], ['wa2', 'em2']]);
});

it('las dos ramas de una división por canal son el mismo intento', function () {
    expect(turns(libraryGraph('replenishment')))->toBe([['wa', 'em']])
        ->and(turns(libraryGraph('winback')))->toBe([['em1'], ['wa', 'em2']]);
});

it('una automatización que da la vuelta no se lee por intentos', function () {
    $graph = drawnGraph(['trigger' => ['trigger'], 'w' => ['wait'], 'em' => ['send_email']], [['trigger', 'w'], ['w', 'em'], ['em', 'w']]);

    expect(MessagePath::of($graph))->toBeNull();
});

it('el aviso del navegador no cuenta como un intento', function () {
    $cart = LibraryAdapter::withPush((array) FlowLibrary::find('abandoned_cart'));

    expect(turns(Graph::fromArray((array) $cart['graph'])))->toBe([['wa1'], ['em1'], ['wa2', 'em2']]);
});

it('pone un paso antes de otro y baja lo que sigue', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'w1' => ['wait'], 'em1' => ['send_email'], 'w2' => ['wait'], 'em2' => ['send_email']],
        [['trigger', 'w1'], ['w1', 'em1'], ['em1', 'w2'], ['w2', 'em2']]));
    $id = $edit->before('em1', 'send_whatsapp', ['template_key' => 'wa_abandoned_cart_1'], 'wa', 'failed');
    $edit->connect($id, 'w2');
    $graph = $edit->graph();

    expect($id)->toBe('wa1')
        ->and(wires($graph))->toBe(['em1→w2', 'trigger→w1', 'w1→wa1', 'w2→em2', 'wa1:failed→em1', 'wa1→w2'])
        ->and(array_map(fn (array $n): float => $n['position']['y'], $graph->nodes))->toEqual(['trigger' => 0, 'w1' => 220, 'wa1' => 440, 'em1' => 660, 'w2' => 880, 'em2' => 1100])
        ->and($edit->marks())->toBe(['added' => ['wa1'], 'changed' => [], 'removed' => []])
        ->and($graph->node('em1')['config'])->toBe([]);
});

it('usa un nombre libre para el paso nuevo', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'wa1' => ['send_whatsapp'], 'wa2' => ['send_whatsapp']], [['trigger', 'wa1'], ['wa1', 'wa2']]));

    expect($edit->before('wa2', 'wait', [], 'wa'))->toBe('wa3');
});

it('agrega un paso al final de cada camino, sin encimarlo', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'wa1' => ['send_whatsapp'], 'em1' => ['send_email']], [['trigger', 'wa1'], ['wa1', 'em1', 'failed']]));
    $wait = $edit->after([['wa1', null], ['em1', null]], 'wait', ['duration' => ['value' => 1, 'unit' => 'days']], 'w');
    $send = $edit->after([[$wait, null]], 'send_email', [], 'em');
    $graph = $edit->graph();
    $ys = array_map(fn (array $n): float => $n['position']['y'], $graph->nodes);

    expect(wires($graph))->toBe(['em1→w1', 'trigger→wa1', 'w1→em2', 'wa1:failed→em1', 'wa1→w1'])
        ->and($send)->toBe('em2')
        ->and($ys['w1'])->toBeGreaterThan($ys['em1'])
        ->and($ys['em2'])->toBeGreaterThan($ys['w1'])
        ->and($edit->marks()['added'])->toBe(['w1', 'em2']);
});

it('si un camino terminaba en «Terminar», lo nuevo va antes', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'em1' => ['send_email'], 'end' => ['exit']], [['trigger', 'em1'], ['em1', 'end']]));
    $wait = $edit->after([['em1', null]], 'wait', [], 'w');

    expect(wires($edit->graph()))->toBe(['em1→'.$wait, 'trigger→em1', $wait.'→end']);
});

it('quita un paso y une lo que lo rodeaba', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'w1' => ['wait'], 'w2' => ['wait'], 'em1' => ['send_email']], [['trigger', 'w1'], ['w1', 'w2'], ['w2', 'em1']]));
    $edit->remove('w2');

    expect(wires($edit->graph()))->toBe(['trigger→w1', 'w1→em1'])
        ->and($edit->marks())->toBe(['added' => [], 'changed' => [], 'removed' => ['w2']]);
});

it('al quitar el último mensaje se van también la espera y el cupón que eran solo suyos', function () {
    $edit = new GraphEdit(libraryGraph('abandoned_cart'));
    $edit->remove('wa2');
    $edit->remove('em2');
    $edit->prune();
    $graph = $edit->graph();

    expect(array_keys($graph->nodes))->toBe(['trigger', 'w1', 'wa1', 'w2', 'em1'])
        ->and(wires($graph))->toBe(['trigger→w1', 'w1→wa1', 'w2→em1', 'wa1:failed→w2', 'wa1→w2'])
        ->and($edit->marks()['removed'])->toBe(['wa2', 'em2', 'cpn', 'w3']);
});

it('una espera que solo servía para terminar se va con el mensaje que tenía después', function () {
    $edit = new GraphEdit(drawnGraph(
        ['trigger' => ['trigger'], 'em1' => ['send_email'], 'w1' => ['wait_event', ['event' => 'order.created']], 'done' => ['exit'], 'em2' => ['send_email']],
        [['trigger', 'em1'], ['em1', 'w1'], ['w1', 'done', 'event'], ['w1', 'em2', 'timeout']],
    ));
    $edit->remove('em2');
    $edit->prune();

    expect(array_keys($edit->graph()->nodes))->toBe(['trigger', 'em1'])
        ->and(wires($edit->graph()))->toBe(['trigger→em1']);
});

it('no se lleva los pasos que sí hacen algo: la tarea, la etiqueta o el aviso', function () {
    $edit = new GraphEdit(drawnGraph(
        ['trigger' => ['trigger'], 'em1' => ['send_email'], 'w1' => ['wait'], 'em2' => ['send_email'], 'tag' => ['tag', ['add' => ['x']]]],
        [['trigger', 'em1'], ['em1', 'w1'], ['w1', 'em2'], ['em2', 'tag']],
    ));
    $edit->remove('em2');
    $edit->prune();

    expect(wires($edit->graph()))->toBe(['em1→w1', 'trigger→em1', 'w1→tag']);
});

it('pone una prueba con dos versiones en el lugar de un correo', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'em1' => ['send_email', ['template_id' => 'tpl_1']], 'tag' => ['tag']], [['trigger', 'em1'], ['em1', 'tag']]));
    $split = $edit->before('em1', 'ab_split', ['variants' => [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]]], 'ab', 'a');
    $copy = $edit->beside('em1', 'send_email', ['template_id' => 'new:1'], 'em');
    $edit->connect($split, $copy, 'b');
    $graph = $edit->graph();

    expect(wires($graph))->toBe(['ab1:a→em1', 'ab1:b→em2', 'em1→tag', 'em2→tag', 'trigger→ab1'])
        ->and($graph->node('em2'))->toMatchArray(['type' => 'send_email', 'config' => ['template_id' => 'new:1']])
        ->and($graph->node('em2')['position']['y'])->toBe($graph->node('em1')['position']['y'])
        ->and($graph->node('em2')['position']['x'])->toBeGreaterThan($graph->node('em1')['position']['x'] + 272);
});

it('una espera pasa a mirar si responden, y quien responde termina con un paso propio', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'wa1' => ['send_whatsapp'], 'w1' => ['wait', ['mode' => 'duration']], 'wa2' => ['send_whatsapp']], [['trigger', 'wa1'], ['wa1', 'w1'], ['w1', 'wa2']]));
    $edit->become('w1', 'wait_event', ['event' => 'message.replied'], 'timeout');
    $edit->finish('w1', 'event');
    $graph = $edit->graph();

    expect(wires($graph))->toBe(['trigger→wa1', 'w1:event→end1', 'w1:timeout→wa2', 'wa1→w1'])
        ->and($graph->node('w1'))->toMatchArray(['type' => 'wait_event', 'config' => ['event' => 'message.replied']])
        ->and($graph->node('w1')['position'])->toEqual(['x' => 0, 'y' => 440])
        ->and($edit->marks())->toBe(['added' => ['end1'], 'changed' => ['w1'], 'removed' => []]);
});

it('mueve el cupón antes del último mensaje y dice que cambió de lugar', function () {
    $edit = new GraphEdit(drawnGraph(
        ['trigger' => ['trigger'], 'cpn' => ['coupon', ['kind' => 'percent', 'amount' => '10']], 'em1' => ['send_email'], 'w1' => ['wait'], 'em2' => ['send_email']],
        [['trigger', 'cpn'], ['cpn', 'em1'], ['em1', 'w1'], ['w1', 'em2']],
    ));
    $edit->move('cpn', 'em2');
    $graph = $edit->graph();
    $ys = array_map(fn (array $n): float => $n['position']['y'], $graph->nodes);

    expect(wires($graph))->toBe(['cpn→em2', 'em1→w1', 'trigger→em1', 'w1→cpn'])
        ->and($graph->node('cpn')['config'])->toBe(['kind' => 'percent', 'amount' => '10'])
        ->and($ys['w1'] < $ys['cpn'] && $ys['cpn'] < $ys['em2'])->toBeTrue()
        ->and($edit->marks())->toBe(['added' => [], 'changed' => ['cpn'], 'removed' => []]);
});

it('cambia solo lo que se le pide de un paso', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'w1' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 6, 'unit' => 'hours']]], 'em1' => ['send_email']], [['trigger', 'w1'], ['w1', 'em1']]));
    $edit->configure('w1', ['duration' => ['value' => 1, 'unit' => 'hours']]);

    expect($edit->graph()->node('w1')['config'])->toBe(['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'hours']])
        ->and($edit->marks()['changed'])->toBe(['w1']);
});

it('sin lugar guardado, acomoda todos los pasos', function () {
    $edit = new GraphEdit(drawnGraph(['trigger' => ['trigger'], 'em1' => ['send_email']], [['trigger', 'em1']], placed: false));
    $edit->before('em1', 'wait', [], 'w');
    $ys = array_map(fn (array $n): float => $n['position']['y'], $edit->graph()->nodes);

    expect($ys)->toEqual(['trigger' => 0, 'em1' => 440, 'w1' => 220]);
});
