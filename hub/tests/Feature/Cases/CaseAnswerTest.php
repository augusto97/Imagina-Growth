<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseWriter;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * La respuesta que propone la IA al resolver un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): con lo que decidió el equipo, sin prometer nada
 * que no esté escrito ahí. Ayudas con el prefijo `can`.
 */

beforeEach(fn () => casSetup($this));

/** @return array{text: string, starter: string} */
function canAsk($test, SupportCase $case): array
{
    return $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/cases/{$case->publicId()}/answer")->assertOk()->json('data');
}

function canNote($test, SupportCase $case, string $body): void
{
    casDo($test, fn (CaseDesk $d) => $d->note($case, $body, [], $test->owner->id));
}

it('escribe la respuesta con lo que decidió el equipo, una vez hasta que pase algo nuevo', function () {
    $ai = FakeAiGateway::install()->replyJson(['decidido' => 'sí', 'respuesta' => 'Tienes razón: la tapa llegó rota. Te enviamos uno nuevo mañana con la guía 551.']);
    $case = casOpen($this, ['tell' => false, 'reference' => 'FV-88', 'what' => 'Ana dice que llegó roto. Su correo es ana@ejemplo.com']);
    canNote($this, $case, 'Hablé con la bodega: le mandamos uno nuevo mañana, guía 551. Nos costó $30.000.');
    expect(canAsk($this, $case))->toBe(['text' => 'Tienes razón: la tapa llegó rota. Te enviamos uno nuevo mañana con la guía 551.', 'starter' => 'Revisamos lo que nos contaste sobre FV-88.']);
    canAsk($this, $case);
    expect($ai->requests)->toHaveCount(1)->and($ai->requests[0]['request']->feature)->toBe('case_answer');
    $sent = (string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($sent)->toContain('guía 551')->toContain('notas_internas_del_equipo')->not->toContain('ana@ejemplo.com')->not->toContain('Ana dice');
    $ai->replyJson(['decidido' => 'sí', 'respuesta' => 'Ya va en camino con la guía 552.']);
    canNote($this, $case, 'Cambió la guía: 552.');
    expect(canAsk($this, $case)['text'])->toBe('Ya va en camino con la guía 552.')->and($ai->requests)->toHaveCount(2);
});

it('no propone nada si nadie ha escrito qué se decidió', function () {
    $ai = FakeAiGateway::install();
    $case = casOpen($this, ['tell' => false]);
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Quiero que me devuelvan la plata.'));
    expect(canAsk($this, $case))->toBe(['text' => '', 'starter' => 'Revisamos lo que nos contaste.'])->and($ai->requests)->toBe([]);
    canNote($this, $case, 'Mañana llamo a la bodega.');
    $ai->replyJson(['decidido' => 'no', 'respuesta' => '']);
    expect(canAsk($this, $case)['text'])->toBe('');
});

it('no promete un reembolso, un cambio ni un descuento que el equipo no escribió, ni usa un monto que solo dijo el cliente', function (string $answer, string $note) {
    $ai = FakeAiGateway::install()->replyJson(['decidido' => 'sí', 'respuesta' => $answer])->replyJson(['decidido' => 'sí', 'respuesta' => $answer]);
    $case = casOpen($this, ['tell' => false, 'what' => 'Pide que le devuelvan los $95.000 o un descuento.']);
    canNote($this, $case, $note);
    expect(canAsk($this, $case)['text'])->toBe('')->and($ai->requests)->not->toBe([]);
})->with([
    'el dinero' => ['Te devolvemos el dinero esta semana.', 'Tiene razón, el envío falló.'],
    'un cambio' => ['Te enviamos uno nuevo.', 'Tiene razón, el envío falló.'],
    'un descuento' => ['Te damos un cupón para tu próxima compra.', 'Tiene razón, el envío falló.'],
    'el monto del cliente' => ['Te reembolsamos $95.000.', 'Aprobado el reembolso.'],
]);

it('reconoce lo que el equipo sí escribió, aunque lo diga con otras palabras', function (string $text, string $team, bool $promises) {
    expect(CaseWriter::promises($text, $team))->toBe($promises);
})->with([
    ['Te devolvemos el dinero en tres días.', 'Aprobado el reembolso, tres días.', false],
    ['Te mandamos uno nuevo.', 'Se le hace el cambio.', false],
    ['El arreglo va sin costo.', 'Garantía: arreglo gratis.', false],
    ['El arreglo va sin costo.', 'Garantía: lo arreglamos.', true],
    ['Lo revisamos y todo quedó bien.', '', false],
    ['Te compensamos con puntos.', 'Lo revisamos.', true],
]);

it('sin IA, da cómo empezar', function () {
    $case = casOpen($this, ['tell' => false]);
    canNote($this, $case, 'Le mandamos uno nuevo.');
    FakeAiGateway::install()->enabled = false;
    expect(canAsk($this, $case))->toBe(['text' => '', 'starter' => 'Revisamos lo que nos contaste.']);
    FakeAiGateway::install()->failWith('budget');
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Otra nota.', [], $this->owner->id));
    expect(canAsk($this, $case)['text'])->toBe('');
    $agent = casAgent($this);
    $this->actingAs($agent)->postJson("/api/w/{$this->ws->publicId()}/cases/{$case->publicId()}/answer")->assertNotFound();
});
