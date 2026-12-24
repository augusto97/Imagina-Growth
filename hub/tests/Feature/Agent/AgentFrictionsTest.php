<?php

use App\Domain\Contacts\Actions\MoveContactData;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Actions\GenerateAgentQuestions;
use App\Domain\Intelligence\Ai\Agent\Actions\GroupAgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Jobs\GroupFrictions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionSignals;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agent\Support\FrictionFixtures;
use Tests\Feature\Home\Support\BriefFixtures;

uses(FrictionFixtures::class, BriefFixtures::class);

/*
 * «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6): qué asunto hace que la IA pase chats al equipo. La cuenta es de chats
 * distintos y la hace el código; la IA junta los del mismo asunto y les pone nombre, una vez por noche. Es la misma lista de preguntas del
 * agente (`ai_agent_questions`), ordenada por lo que cuesta.
 */
beforeEach(fn () => $this->setUpFrictions());

/** Tres chats que preguntan por la entrega, para las pruebas que empiezan con un freno ya encontrado. */
function frictionDelivery($test, int $chats = 3, ?string $team = null): AgentQuestion
{
    for ($i = 0; $i < $chats; $i++) {
        $test->passed($test->chatOf('Laura'), '¿Cuánto se demora el envío?', $team, query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->replyJson(['asuntos' => [$test->theme('tus tiempos de entrega', array_map(fn (int $n) => 's'.$n, range(1, $chats)), 'Varios clientes preguntan cuánto se demora la entrega. ¿Qué les digo?',
        '¿Cuánto se demora el envío?', ['respondidas' => $team !== null ? array_map(fn (int $n) => 's'.$n, range(1, $chats)) : []])], 'ajenas' => []]);
    $test->group();
    $questions = $test->questions();

    return end($questions);
}

it('junta los chats en los que no supo lo mismo y cuenta chats distintos: el mismo chat, una vez', function () {
    $laura = $this->chatOf('Laura');
    $this->missed($laura, '¿Cuánto se demora el envío? Soy Laura, mi correo es laura@correo.co', 'tiempo entrega');
    $this->askedTeam($laura, '¿Y entonces?', '¿Cuánto se demora un envío a Cali?');
    $this->passed($laura, 'Llevo rato esperando esa respuesta');
    $this->passed($this->chatOf('Pedro'), '¿Cuándo me llega a Medellín?', summary: 'Pedro quiere saber cuándo le llega el pedido a Medellín.');
    $this->missed($this->chatOf('Sofía'), '¿En cuántos días entregan?', 'días de entrega');
    // Lo que no es de no saber: pidió una persona, estaba molesta o ya compraba.
    foreach (['asked_for_person', 'upset', 'ready_to_buy'] as $reason) {
        $this->passed($this->chatOf('Mateo'), '¿Cuánto se demora el envío?', reason: $reason, query: 'tiempo entrega');
    }
    // Ni un proveedor, ni «Pruébalo», ni lo de hace más de 30 días, ni lo que solo vale para una persona.
    $this->passed($this->chatOf('Proveedor', 'supplier'), '¿Cuánto se demora el envío?', query: 'tiempo entrega');
    $this->turnIn($this->chatOf('Prueba'), '¿Cuánto se demora el envío?', ['is_test' => true, 'status' => 'handoff', 'handoff_reason' => 'needs_person']);
    $old = $this->passed($this->chatOf('Vieja'), '¿Cuánto se demora el envío?', query: 'tiempo entrega');
    ($this->in)(fn () => AgentTurn::query()->whereKey($old->id)->toBase()->update(['created_at' => now()->subDays(31)]));
    $this->askedTeam($this->chatOf('Única'), '¿Ya salió el mío?', '¿Ya salió el pedido de esta persona?', reusable: false);

    $ai = FakeAiGateway::install()->replyJson(['asuntos' => [
        $this->theme('tus tiempos de entrega', ['s1', 's2', 's3', 's4', 's5'], 'Varios clientes preguntan cuánto se demora la entrega. ¿Qué les digo?', '¿Cuánto se demora el envío?'),
    ], 'ajenas' => []]);
    $this->group();

    // La IA solo ve lo que hace falta para juntarlos: cinco señales, sin nombres ni datos.
    $prompt = (string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($ai->requests)->toHaveCount(1)->and($ai->requests[0]['request']->feature)->toBe('agent_frictions')
        ->and($prompt)->toContain('[s5]')->not->toContain('[s6]')->not->toContain('laura@correo.co')->not->toContain('Laura')->not->toContain('Pedro');

    [$q] = $this->questions();
    expect($q->theme)->toBe('tus tiempos de entrega')->and($q->status)->toBe('pending')->and($q->target)->toBe('faq')->and($q->origin)->toBe('friction')
        ->and($q->question)->toBe('Varios clientes preguntan cuánto se demora la entrega. ¿Qué les digo?')
        // Lo que se guarda para mostrarlo tampoco dice quién es.
        ->and(json_encode($q->context, JSON_UNESCAPED_UNICODE))->not->toContain('laura@correo.co')->not->toContain('Laura');

    $list = $this->frictions();
    expect($list['days'])->toBe(30)->and($list['data'])->toHaveCount(1)
        ->and($list['data'][0])->toMatchArray(['id' => $q->publicId(), 'kind' => 'unknown', 'theme' => 'tus tiempos de entrega', 'count' => 3, 'all_passed' => false]);

    // La misma cifra en «Te pregunta», en «Para hoy» y en «Ver los chats».
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/questions")->assertOk()->assertJsonPath('data.0.id', $q->publicId())->assertJsonPath('data.0.chats', 3)->assertJsonPath('data.0.theme', 'tus tiempos de entrega');
    $point = $this->brief($this->ws, $this->owner)->find('agent_friction:'.$q->publicId());
    expect($point?->magnitude)->toBe(3.0)->and($point?->title)->toBe('En 3 chats la IA se quedó sin respuesta: no sabe tus tiempos de entrega');
    $chats = $this->actingAs($this->owner)->getJson("{$this->api}/agent/frictions/{$q->publicId()}/chats")->assertOk()->json();
    expect($chats['total'])->toBe(3)->and($chats['data'])->toHaveCount(3)
        ->and(collect($chats['data'])->pluck('name')->all())->toEqualCanonicalizing(['Laura', 'Pedro', 'Sofía'])
        ->and(collect($chats['data'])->firstWhere('name', 'Laura')['chat'])->toBe($laura->publicId());
});

it('cuando todos pasaron al equipo, lo dice así', function () {
    $q = frictionDelivery($this);
    expect($this->frictions()['data'][0])->toMatchArray(['id' => $q->publicId(), 'count' => 3, 'all_passed' => true])
        ->and($this->brief($this->ws, $this->owner)->find('agent_friction:'.$q->publicId())?->title)->toBe('3 chats pasaron a tu equipo porque la IA no sabe tus tiempos de entrega');
});

it('un turno que sí respondió con el catálogo, que no pudo leer la tienda o que pidió comprobar quién es no es algo que no sepa', function () {
    for ($i = 0; $i < 3; $i++) {
        // Buscó en la biblioteca y no encontró, pero el catálogo tenía la respuesta.
        $this->turnIn($this->chatOf(), '¿Cuánto vale la pintura azul?', [], [['search_knowledge', ['query' => 'pintura azul'], ['found' => false]], ['search_products', ['query' => 'pintura azul'], ['products' => [['name' => 'Azul']]]]]);
        // Buscó dos veces y a la segunda encontró.
        $this->turnIn($this->chatOf(), '¿Dan garantía?', [], [['search_knowledge', ['query' => 'garantia'], ['found' => false]], ['search_knowledge', ['query' => 'devoluciones'], ['found' => true, 'results' => [['text' => '…']]]]]);
        // La tienda no respondió: no es de saber.
        $this->turnIn($this->chatOf(), '¿Cómo va mi pedido?', ['status' => 'handoff', 'handoff_reason' => 'needs_person'], [['get_order_status', ['order_number' => '10'], ['checked' => false, 'order_number' => '10']]]);
        // Una acción del negocio que falló: tampoco.
        $this->turnIn($this->chatOf(), '¿Tengo garantía vigente?', ['status' => 'handoff', 'handoff_reason' => 'needs_person'], [['action_garantia', ['serial' => '1'], ['ok' => false, 'error' => 'timeout']]]);
        // En el chat de la web, faltaba que comprobara quién es (0.90.0): sus citas sí se saben.
        $this->turnIn($this->chatOf(), '¿Cuándo es mi cita?', ['status' => 'handoff', 'handoff_reason' => 'needs_person'], [['find_appointments', [], ['needs_identity' => true, 'message' => 'Pídele que lo compruebe.']]]);
        // Lo que autoriza el equipo (0.90.0): esperaba el permiso o ya le habían dicho que no. Sí sabía hacerlo.
        $this->turnIn($this->chatOf(), 'Resérvame un cupo', ['status' => 'handoff', 'handoff_reason' => 'needs_person'], [['send_charge', ['charge' => 'cupo'], ['ok' => false, 'asked' => true, 'approval' => true, 'note' => 'x']]]);
        $this->turnIn($this->chatOf(), 'Porfa, el cupo', ['status' => 'handoff', 'handoff_reason' => 'needs_person'], [['cancel_appointment', [], ['ok' => false, 'denied' => true, 'note' => 'x']]]);
    }
    $ai = FakeAiGateway::install();
    $this->group();

    expect($ai->requests)->toBe([])->and($this->questions())->toBe([])->and($this->frictions()['data'])->toBe([]);
});

it('sin IA junta por las mismas palabras, sin mezclar dos asuntos', function (string $why) {
    foreach (['tiempo de entrega', 'tiempos de entrega a Cali', 'entrega tiempo'] as $query) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: $query);
    }
    foreach (['costo de envío Pasto', 'costo del envío', 'costo envíos'] as $query) {
        $this->missed($this->chatOf(), '¿Cuánto vale el envío?', $query);
    }
    $this->missed($this->chatOf(), '¿Tienen parqueadero?', 'parqueadero');
    $ai = FakeAiGateway::install();
    $why === 'apagada' ? $ai->enabled = false : $ai->failWith('budget');
    $this->group();

    $rows = $this->frictions()['data'];
    expect($rows)->toHaveCount(2)->and(array_column($rows, 'count'))->toBe([3, 3])->and(array_column($rows, 'theme'))->toBe([null, null])
        ->and(collect($rows)->pluck('question.question')->all())->toEqualCanonicalizing([
            'Varios clientes preguntaron «¿Cuánto se demora el envío?». ¿Qué les respondo?', 'Varios clientes preguntaron «¿Cuánto vale el envío?». ¿Qué les respondo?']);
    $point = $this->brief($this->ws, $this->owner)->find('agent_friction:'.$rows[0]['id']);
    expect($point?->title)->toContain('no sabe responder «¿Cuánto');
})->with(['apagada', 'sin saldo']);

it('un asunto que ya existe conserva su nombre y su pregunta: lo nuevo se suma', function () {
    $q = frictionDelivery($this);
    $this->travel(1)->days();
    $this->passed($this->chatOf('Ana'), '¿Llegan antes de Navidad?');
    $this->missed($this->chatOf('Iván'), '¿Tienen parqueadero?', 'parqueadero');
    $ai = FakeAiGateway::install()->replyJson(['asuntos' => [['codigo' => 't1'] + $this->theme('la demora de tus envíos', ['s1'], '¿Otra pregunta?')], 'ajenas' => []]);
    $this->group();

    $prompt = (string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($prompt)->toContain('[t1] tus tiempos de entrega')->and($this->questions())->toHaveCount(1);
    [$same] = $this->questions();
    expect([$same->id, $same->theme, $same->question])->toBe([$q->id, $q->theme, $q->question])->and($this->frictions()['data'][0]['count'])->toBe(4);

    // Si la IA lo propone como nuevo con casi el mismo nombre, tampoco se repite.
    $this->travel(1)->days();
    $this->passed($this->chatOf('Eva'), '¿Y si vivo en Leticia?');
    FakeAiGateway::install()->replyJson(['asuntos' => [$this->theme('los tiempos de entrega', ['s2'], '¿En cuánto entregan?')], 'ajenas' => []]);
    $this->group();
    expect($this->questions())->toHaveCount(1)->and($this->frictions()['data'][0]['count'])->toBe(5);
});

it('se suma a la pregunta que el agente ya había hecho, en lugar de hacer otra', function () {
    $asked = ($this->in)(fn () => AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => '¿Cuánto se demoran las entregas a otras ciudades?', 'kind' => 'unknown', 'target' => 'faq',
        'context' => ['why' => 'Me lo preguntaron.', 'situation' => '¿Cuánto se demora el envío?'], 'origin' => 'ai', 'question_hash' => sha1('x'), 'status' => 'pending', 'asks' => 2]));
    for ($i = 0; $i < 3; $i++) {
        $this->passed($this->chatOf(), '¿Cuándo llega?');
    }
    FakeAiGateway::install()->replyJson(['asuntos' => [['codigo' => 't1'] + $this->theme('tus tiempos de entrega', ['s1', 's2', 's3'])], 'ajenas' => []]);
    $this->group();

    [$q] = $this->questions();
    expect($this->questions())->toHaveCount(1)->and($q->id)->toBe($asked->id)->and($q->question)->toBe($asked->question)->and($q->theme)->toBe('tus tiempos de entrega')
        ->and($this->frictions()['data'][0])->toMatchArray(['id' => $asked->publicId(), 'count' => 3]);
});

it('con menos de 3 chats no se muestra; cuando llega el que falta, sí', function () {
    $this->passed($this->chatOf('Laura'), '¿Dan garantía?', query: 'garantía');
    $this->passed($this->chatOf('Pedro'), '¿Tiene garantía?', query: 'garantía');
    $theme = $this->theme('si das garantía', ['s1', 's2', 's3'], '¿Qué garantía ofrecen?', '¿Dan garantía?');
    FakeAiGateway::install()->replyJson(['asuntos' => [$theme], 'ajenas' => []]);
    $this->group();
    expect($this->questions())->toBe([])->and($this->frictions()['data'])->toBe([])->and($this->frictions()['results'])->toBe([]);

    $this->travel(1)->days();
    $this->passed($this->chatOf('Ana'), '¿Y si sale mala?');
    FakeAiGateway::install()->replyJson(['asuntos' => [$theme], 'ajenas' => []]);
    $this->group();
    expect($this->frictions()['data'][0])->toMatchArray(['theme' => 'si das garantía', 'count' => 3]);
});

it('la IA se usa una vez por noche y solo si hay algo nuevo; lo que descartó no vuelve a ir', function () {
    $this->passed($this->chatOf(), '¿Dónde va mi pedido?');
    $this->passed($this->chatOf(), '¿Dan garantía?');
    $ai = FakeAiGateway::install()->replyJson(['asuntos' => [], 'ajenas' => ['s1']]);
    $this->group();
    $this->nextNight(); // nada nuevo
    expect($ai->requests)->toHaveCount(1);

    $this->passed($this->chatOf(), '¿Tienen garantía?');
    $ai->replyJson(['asuntos' => [], 'ajenas' => []]);
    $this->group();
    $prompt = (string) json_encode($ai->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($prompt)->toContain('garantía')->not->toContain('mi pedido');
});

it('respeta el tope diario de llamadas del aprendizaje', function () {
    config(['igr-ai.learning.daily_calls' => 0]);
    for ($i = 0; $i < 3; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    $ai = FakeAiGateway::install();
    $this->group();
    expect($ai->requests)->toBe([])->and($this->frictions()['data'][0]['count'])->toBe(3);
});

it('lo que la IA no alcanzó a ver se suma a lo que acaba de juntar, sin hacer otra pregunta de lo mismo', function () {
    config(['igr-ai.frictions.batch' => 10, 'igr-ai.frictions.batches' => 1]);
    for ($i = 0; $i < 14; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    $ai = FakeAiGateway::install()->replyJson(['asuntos' => [
        $this->theme('tus tiempos de entrega', array_map(fn (int $i): string => 's'.$i, range(1, 10)), 'Varios clientes preguntan cuánto se demora la entrega. ¿Qué les digo?', '¿Cuánto se demora el envío?'),
    ], 'ajenas' => []]);
    $this->group();

    expect($ai->requests)->toHaveCount(1)->and($this->questions())->toHaveCount(1)
        ->and($this->frictions()['data'][0])->toMatchArray(['theme' => 'tus tiempos de entrega', 'count' => 14]);
});

it('si la IA se demora, no la espera toda la noche: guarda lo que juntó y suma lo demás por palabras', function () {
    config(['igr-ai.frictions.batch' => 10]);
    for ($i = 0; $i < 12; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    $seconds = null;
    $ai = FakeAiGateway::install()->during(function () use (&$seconds): void {
        // El plazo es uno para la llamada con sus reintentos: el trabajo no muere a mitad.
        $seconds = AiDeadline::clamp(999.0);
        $this->travel(4)->minutes();
    })->replyJson(['asuntos' => [
        $this->theme('tus tiempos de entrega', array_map(fn (int $i): string => 's'.$i, range(1, 10)), '¿En cuánto entregan?', '¿Cuánto se demora el envío?'),
    ], 'ajenas' => []]);
    $this->group();

    expect($ai->requests)->toHaveCount(1)->and($seconds)->toBeLessThanOrEqual(180.0)
        ->and($this->frictions()['data'][0])->toMatchArray(['theme' => 'tus tiempos de entrega', 'count' => 12]);
});

it('no guarda un nombre que no dice nada, con datos de alguien o con una cifra que nadie dijo', function (string $name) {
    for ($i = 0; $i < 3; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->replyJson(['asuntos' => [$this->theme($name, ['s1', 's2', 's3'], '¿En cuánto entregan?', '¿Cuánto se demora el envío?')], 'ajenas' => []]);
    $this->group();
    $row = $this->frictions()['data'][0];
    expect($row['theme'])->toBeNull()->and($row['count'])->toBe(3)->and($row['question']['question'])->toBe('¿En cuánto entregan?');
})->with(['otras preguntas', 'información general', 'el pedido de laura@correo.co', 'si entregas en 48 horas', '']);

it('lo que respondió el equipo llega listo para corregir solo si dijo lo mismo', function () {
    $this->passed($this->chatOf('Laura'), '¿Cuánto se demora el envío?', 'Hola Laura, se demora de 3 a 5 días hábiles.');
    $this->passed($this->chatOf('Pedro'), '¿Cuándo llega?', 'Hola Pedro! Entre 3 y 5 días hábiles.');
    $this->askedTeam($this->chatOf('Ana'), '¿En cuánto entregan?', '¿En cuánto entregan?', 'De 3 a 5 días hábiles');
    $theme = $this->theme('tus tiempos de entrega', ['s1', 's2', 's3'], '¿En cuánto entregan?', '¿Cuánto se demora el envío?', ['respondidas' => ['s1', 's2', 's3']]);
    FakeAiGateway::install()->replyJson(['asuntos' => [$theme], 'ajenas' => []]);
    $this->group();

    $row = $this->frictions()['data'][0];
    // Tal cual lo escribió el equipo, sin el saludo ni el nombre: la IA no redacta nada.
    expect($row['question']['proposed_answer'])->toBeIn(['Se demora de 3 a 5 días hábiles.', 'Entre 3 y 5 días hábiles.', 'De 3 a 5 días hábiles'])
        ->and($row['question']['differ'])->toBeFalse()->and($row['question']['replies'])->toHaveCount(1);

    // Alguien respondió otra cosa: no se elige por el dueño, se muestran las dos.
    $this->travel(1)->days();
    $this->passed($this->chatOf('Iván'), '¿Cuánto tarda?', 'Hola, son 8 días hábiles.');
    FakeAiGateway::install()->replyJson(['asuntos' => [['codigo' => 't1'] + $this->theme('', ['s1'], more: ['respondidas' => ['s1']])], 'ajenas' => []]);
    $this->group();
    $row = $this->frictions()['data'][0];
    expect($row['question']['proposed_answer'])->toBeNull()->and($row['question']['differ'])->toBeTrue()->and($row['question']['replies'])->toHaveCount(2)
        ->and($row['question']['replies'][1]['text'])->toContain('8 días hábiles');
    $point = $this->brief($this->ws, $this->owner)->find('agent_friction:'.$row['id']);
    expect($point?->why)->toBe('Tu equipo lo ha respondido de formas distintas: dile cuál es la correcta y la IA contesta sola.');
});

it('lo que decidió el equipo sobre algo que quería hacer la IA no es una respuesta para otros clientes', function () {
    $turn = $this->askedTeam($this->chatOf(), '¿Me reservas el viernes?', 'Reservar un cupo. Día: viernes', 'No: ese día no abrimos');
    ($this->in)(function () use ($turn) {
        $q = TeamQuestion::query()->sole();
        expect(FrictionSignals::team($turn, [$q], []))->toBe('No: ese día no abrimos.');
        $q->forceFill(['kind' => 'approval'])->save();
        expect(FrictionSignals::team($turn, [$q], []))->toBe('');
    });
});

it('lo que respondió hace más de 30 días deja de contar: manda lo que dice ahora', function () {
    frictionDelivery($this, team: 'De 3 a 5 días hábiles.');
    $this->travel(20)->days();
    foreach (['Ana', 'Luis', 'Eva'] as $name) {
        $this->passed($this->chatOf($name), '¿Cuánto se demora el envío?', 'Ahora entregamos en 24 horas.', query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->enabled = false;
    $this->group();
    $row = $this->frictions()['data'][0];
    expect($row['count'])->toBe(6)->and($row['question'])->toMatchArray(['differ' => true, 'proposed_answer' => null]);

    $this->travel(12)->days();
    $this->group();
    $row = $this->frictions()['data'][0];
    expect($row['count'])->toBe(3)->and($row['question'])->toMatchArray(['differ' => false, 'proposed_answer' => 'Ahora entregamos en 24 horas.'])
        ->and($row['question']['replies'])->toBe([['text' => 'Ahora entregamos en 24 horas.', 'times' => 3]]);
});

it('contestar cierra el freno, deja la pregunta frecuente y cierra lo que buscó y no encontró', function () {
    ($this->in)(fn () => app(RecordKnowledgeGap::class)->handle($this->ws->id, '¿Cuánto se demora el envío?'));
    $q = frictionDelivery($this, team: 'De 3 a 5 días hábiles.');
    $answer = $this->frictions()['data'][0]['question']['proposed_answer'];
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => $answer, 'save_as' => 'faq'])->assertOk()->assertJsonPath('data.status', 'answered');

    expect($this->frictions()['data'])->toBe([])->and(($this->in)(fn () => KnowledgeGap::query()->sole()->status))->toBe('answered')
        ->and($this->keys($this->brief($this->ws, $this->owner)->all()))->not->toContain('agent_friction:'.$q->publicId(), 'agent_questions', 'agent_gaps');
});

it('dice si sirvió, con periodos del mismo largo, y no canta victoria antes de tiempo', function () {
    // Hace 40 días, uno; en los 12 días antes de contestarlo, cinco.
    for ($i = 0; $i < 5; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->enabled = false;
    $this->group();
    [$q] = $this->questions();
    $this->travel(1)->hours();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => 'De 3 a 5 días hábiles.', 'save_as' => 'faq'])->assertOk();

    $this->travel(3)->days();
    $this->group();
    expect($this->frictions()['data'])->toBe([])->and($this->frictions()['results'][0])->toMatchArray(['id' => $q->publicId(), 'state' => 'early', 'days' => 3, 'after' => 0]);

    $this->travel(9)->days();
    $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    $this->group();
    expect($this->frictions()['results'][0])->toMatchArray(['state' => 'better', 'days' => 12, 'before' => 5, 'after' => 1]);

    // A los 30 días se compara con los 30 de antes, y pasado un tiempo deja de decirlo.
    $this->travel(30)->days();
    expect($this->frictions()['results'][0])->toMatchArray(['state' => 'better', 'days' => 30, 'before' => 5, 'after' => 1]);
    $this->travel(30)->days();
    expect($this->frictions()['results'])->toBe([]);
});

it('si lo contestó y sigue pasando igual, vuelve con lo que hay que revisar', function () {
    $q = frictionDelivery($this, 4);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => 'Depende.', 'save_as' => 'faq'])->assertOk();
    $source = ($this->in)(fn () => $q->fresh()->result_id);
    $this->travel(8)->days();
    for ($i = 0; $i < 3; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->enabled = false;
    $this->group();

    $list = $this->frictions();
    expect($list['results'])->toBe([])->and($list['data'][0])->toMatchArray(['id' => $q->publicId(), 'kind' => 'again', 'count' => 3, 'theme' => 'tus tiempos de entrega'])
        ->and($list['data'][0]['since'])->toBe(($this->in)(fn () => $q->fresh()->answered_at->toIso8601String()))->and($list['data'][0]['to'])->toBe('bandeja/agente?seccion=resumen&freno='.$q->publicId());
    // La hoja dice qué se le enseñó y dónde corregirlo.
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/frictions/{$q->publicId()}/check")->json('to'))->toBe('bandeja/agente?seccion=conocimiento&fuente=kns_'.$source)
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/agent/frictions/{$q->publicId()}/chats")->json())->toMatchArray(['kind' => 'again', 'total' => 3]);
    $point = $this->brief($this->ws, $this->owner)->find('agent_friction_again:'.$q->publicId());
    expect($point?->fix['kind'])->toBe('link')->and($point?->title)->toBe('Ya le enseñaste tus tiempos de entrega, y 3 chats más se quedaron sin respuesta');
});

it('lo que el dueño descartó o dejó para su equipo no vuelve', function (array $done) {
    $q = frictionDelivery($this);
    [$path, $body] = $done;
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/{$path}", $body)->assertOk();
    $this->travel(8)->days();
    for ($i = 0; $i < 4; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->enabled = false;
    $this->group();
    expect($this->questions())->toHaveCount(1)->and($this->frictions()['data'])->toBe([])->and($this->frictions()['results'])->toBe([]);
})->with([[['dismiss', []]], [['answer', ['answer' => '', 'save_as' => 'handoff']]]]);

it('en «Para hoy» el freno no se repite como pregunta suelta', function () {
    $loose = ($this->in)(fn () => AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => '¿Abren los festivos?', 'kind' => 'unknown', 'target' => 'faq', 'origin' => 'ai', 'question_hash' => sha1('f'),
        'status' => 'pending', 'asks' => 9]));
    $q = frictionDelivery($this);

    $brief = $this->brief($this->ws, $this->owner);
    $points = collect($brief->all())->keyBy('key');
    expect($points['agent_friction:'.$q->publicId()]->fix)->toMatchArray(['kind' => 'answer', 'payload' => ['question' => $q->publicId()]])
        // Las demás preguntas, sin contar la del freno.
        ->and($points['agent_questions']->title)->toBe('Tu agente tiene 1 pregunta para ti')->and($points['agent_questions']->fix['payload']['question'])->toBe($loose->publicId())
        // Uno solo del agente entre los tres primeros.
        ->and(array_values(array_filter($brief->top, fn ($p) => $p->group === 'agent')))->toHaveCount(1);
    // Quien no lo puede contestar no lo tiene en su lista.
    expect($this->keys($this->brief($this->ws, null, WorkspaceRole::Marketing)->all()))->not->toContain('agent_friction:'.$q->publicId());
});

it('con «Que me pregunte lo que no sabe» apagado se ve en «Cómo va», sin ponerlo en «Para hoy»', function () {
    ($this->in)(fn () => AgentSettings::current($this->ws->id)->forceFill(['learning' => ['ask' => false]])->save());
    $q = frictionDelivery($this);
    expect($this->frictions()['data'])->toHaveCount(1)
        ->and($this->keys($this->brief($this->ws, $this->owner)->all()))->not->toContain('agent_friction:'.$q->publicId(), 'agent_questions');
});

it('una pregunta del día siguiente no repite lo que ya es un freno', function () {
    frictionDelivery($this);
    $ai = FakeAiGateway::install()->replyJson(['preguntas' => []]);
    ($this->in)(fn () => app(GenerateAgentQuestions::class)->handle($this->ws));
    $prompt = collect($ai->requests)->map(fn (array $r) => (string) json_encode($r['request']->messages, JSON_UNESCAPED_UNICODE))->implode(' ');
    expect($prompt)->not->toContain('Pasó el chat a una persona');
});

it('al borrar a una persona, su chat sale de la cuenta, de la lista y de los ejemplos', function () {
    $laura = $this->chatOf('Laura');
    $this->passed($laura, '¿Cuánto se demora hasta mi finca?', 'Hola Laura, a la finca son 9 días.');
    foreach (['Pedro', 'Ana', 'Iván'] as $name) {
        $this->passed($this->chatOf($name), '¿Cuánto se demora el envío?', 'De 3 a 5 días hábiles.');
    }
    FakeAiGateway::install()->replyJson(['asuntos' => [$this->theme('tus tiempos de entrega', ['s1', 's2', 's3', 's4'], '¿En cuánto entregan?', '¿Cuánto se demora el envío?', ['respondidas' => ['s1', 's2', 's3', 's4']])], 'ajenas' => []]);
    $this->group();
    $q = $this->questions()[0];
    expect($this->frictions()['data'][0]['count'])->toBe(4)->and(json_encode($q->context, JSON_UNESCAPED_UNICODE))->toContain('finca');

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, Contact::query()->findOrFail($laura->contact_id)));

    $row = $this->frictions()['data'][0];
    $chats = $this->actingAs($this->owner)->getJson("{$this->api}/agent/frictions/{$q->publicId()}/chats")->json();
    expect($row['count'])->toBe(3)->and($chats['total'])->toBe(3)->and(json_encode($q->fresh()->context, JSON_UNESCAPED_UNICODE))->not->toContain('finca')
        // Lo que respondió el equipo a los demás se queda, y ahora sí dice lo mismo.
        ->and($row['question']['proposed_answer'])->toBe('De 3 a 5 días hábiles.')->and($row['question']['examples'])->not->toBe([]);
});

it('al unir dos contactos no se pierde nada: sus dos chats quedan en uno y cuentan una vez', function () {
    $q = frictionDelivery($this, 4);
    [$a, $b] = ($this->in)(fn () => Contact::query()->orderBy('id')->limit(2)->get()->all());
    ($this->in)(fn () => app(MoveContactData::class)->handle($this->ws->id, $a->id, $b->id));
    expect($this->frictions()['data'][0])->toMatchArray(['id' => $q->publicId(), 'count' => 3])
        ->and(($this->in)(fn () => AgentTurn::query()->where('friction_id', $q->id)->count()))->toBe(4);
});

it('con el tiempo lo viejo se purga con los turnos y el freno desaparece solo', function () {
    $q = frictionDelivery($this);
    $this->travel(31)->days();
    expect($this->frictions()['data'])->toBe([]);
    $this->travel(150)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(($this->in)(fn () => [$q->fresh()?->context, AgentTurn::query()->count()]))->toBe([null, 0]);
});

it('quien no administra la bandeja lo ve sin poder contestar, y solo abre los chats que le tocan', function () {
    $q = frictionDelivery($this, team: 'De 3 a 5 días hábiles.');
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $list = $this->frictions($agent);
    expect($list['data'][0])->toMatchArray(['count' => 3, 'theme' => 'tus tiempos de entrega', 'question' => null, 'to' => null]);

    $chats = $this->actingAs($agent)->getJson("{$this->api}/agent/frictions/{$q->publicId()}/chats")->assertOk()->json();
    expect($chats)->toMatchArray(['kind' => 'unknown', 'theme' => 'tus tiempos de entrega', 'name' => null, 'total' => 3])->and($chats['visible'])->toBeLessThanOrEqual(3);
    $mine = ($this->in)(fn () => Conversation::query()->orderBy('id')->first());
    ($this->in)(fn () => Conversation::query()->where('id', '!=', $mine->id)->update(['assignee_id' => $this->owner->id]));
    ($this->in)(fn () => $mine->forceFill(['assignee_id' => $agent->id])->save());
    $chats = $this->actingAs($agent)->getJson("{$this->api}/agent/frictions/{$q->publicId()}/chats")->assertOk()->json();
    expect($chats['total'])->toBe(3)->and(collect($chats['data'])->pluck('chat'))->toContain($mine->publicId());

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->api}/agent/frictions")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/frictions/{$q->publicId()}/check")->assertForbidden();
});

it('corre de madrugada en la hora de cada negocio, una vez, también con el agente apagado', function () {
    Queue::fake([GroupFrictions::class]);
    $this->passed($this->chatOf(), '¿Dan garantía?');
    ($this->in)(fn () => AgentSettings::current($this->ws->id)->forceFill(['enabled' => false])->save());
    $this->artisan('igr:agent:frictions')->assertSuccessful(); // 10 a. m. en Bogotá
    Queue::assertNotPushed(GroupFrictions::class);

    $this->travelTo(CarbonImmutable::parse('2026-12-03 03:47', 'America/Bogota'));
    $this->artisan('igr:agent:frictions')->assertSuccessful();
    Queue::assertPushed(GroupFrictions::class, fn (GroupFrictions $job) => $job->workspaceId() === $this->ws->id && $job->queue === 'ai');

    ($this->in)(fn () => app(GroupAgentFrictions::class)->handle($this->ws));
    $this->travel(1)->hours();
    $this->artisan('igr:agent:frictions')->assertSuccessful();
    Queue::assertPushed(GroupFrictions::class, 1);
});

it('un negocio sin frenos no ve nada', function () {
    expect($this->frictions())->toMatchArray(['data' => [], 'results' => []]);
});
