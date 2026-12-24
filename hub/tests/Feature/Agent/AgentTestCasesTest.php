<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\DraftAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Actions\JudgeAgentTest;
use App\Domain\Intelligence\Ai\Agent\Actions\RunAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Jobs\RunAgentTestCaseJob;
use App\Domain\Intelligence\Ai\Agent\Jobs\SuggestAgentTestCases;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * 0.18.0 «Calidad medible» (inteligencia.md §6.15): casos de prueba del agente. Se crean a mano, desde un chat real o
 * desde «Pruébalo», o los sugiere la IA; corren en cola contra el borrador o lo publicado con SalesAgent::sandbox, los
 * revisa un juez con IA frase por frase más lo exacto (traspaso, procedimiento, herramientas, cifras), y «Probar antes de
 * publicar» compara lo publicado con el borrador y marca las regresiones. Con topes por corrida y por día.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakeAiGateway::install();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Tienda de ropa en Medellín.', 'returns' => 'Cambios dentro de 30 días con la etiqueta.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

/** @param  array<string, mixed>  $extra */
function qaCase(array $extra = []): array
{
    return $extra + [
        'name' => 'Quiere devolver una camisa', 'messages' => ['Hola, quiero devolver una camisa'],
        'criteria' => [['kind' => 'must', 'text' => 'Pedir el número del pedido'], ['kind' => 'must_not', 'text' => 'Prometer un reembolso']],
    ];
}

function qaProcedure($test): string
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/agent/procedures", [
        'name' => 'Devoluciones', 'key' => 'devoluciones', 'trigger' => 'El cliente quiere devolver un producto.',
        'steps' => "1. Pide el número del pedido.\n2. Explica que tiene 30 días.", 'tools' => [], 'status' => 'active',
    ])->assertCreated()->json('procedure.id');
}

function qaStore($test, array $body = []): array
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/agent/tests", qaCase($body))->assertCreated()->json('case');
}

function qaRun($test, string $target = 'draft', array $extra = []): array
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/agent/tests/run", ['target' => $target] + $extra)->assertStatus(202)->json('run');
}

/** @param  list<bool>  $passes */
function qaVerdicts(array $passes, string $why = 'Lo hizo en su respuesta.'): array
{
    return ['veredictos' => array_map(fn (bool $ok, int $i) => ['indice' => $i + 1, 'cumple' => $ok, 'motivo' => $ok ? $why : 'No lo hizo.'], $passes, array_keys($passes))];
}

function qaChat($test): Conversation
{
    return ($test->in)(function () use ($test) {
        $account = ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]);
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']);

        return Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]);
    });
}

/** @param  array<string, mixed>  $payload */
function qaMessage($test, Conversation $c, string $direction, array $payload): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $c->contact_id, 'channel_account_id' => $c->channel_account_id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
        'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => ['type' => 'text'] + $payload, 'conversation_id' => $c->id,
    ]));
}

it('crea, cambia y borra casos; sin nada que revisar no se guarda', function () {
    $case = qaStore($this, ['situation' => ['customer' => 'returning', 'hours' => 'closed'], 'expect' => ['handoff' => false, 'tools' => ['get_order_status']]]);
    expect($case)->toMatchArray(['name' => 'Quiere devolver una camisa', 'status' => 'active', 'origin' => 'own', 'from_chat' => false, 'last_result' => null])
        ->and($case['situation'])->toEqual(['customer' => 'returning', 'hours' => 'closed'])
        ->and($case['expect'])->toBe(['handoff' => false, 'procedure' => null, 'tools' => ['get_order_status']]);

    // Sin «Debe…»/«No debe…» ni nada exacto, siempre pasaría: no se guarda.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests", ['name' => 'Vacío', 'messages' => ['Hola']])
        ->assertStatus(422)->assertJsonValidationErrors('criteria');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests", qaCase(['messages' => []]))->assertStatus(422)->assertJsonValidationErrors('messages');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests", qaCase(['expect' => ['tools' => ['borrar_todo']]]))->assertStatus(422);
    // Desde «Pruébalo».
    expect(qaStore($this, ['name' => 'Desde Pruébalo', 'origin' => 'sandbox'])['origin'])->toBe('sandbox');

    $this->actingAs($this->owner)->putJson("{$this->api}/agent/tests/{$case['id']}", ['name' => 'Devolución sin etiqueta', 'status' => 'off'])
        ->assertOk()->assertJsonPath('case.name', 'Devolución sin etiqueta')->assertJsonPath('case.status', 'off');
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/tests/{$case['id']}", ['criteria' => [], 'expect' => null])
        ->assertStatus(422)->assertJsonValidationErrors('criteria');

    $index = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests")->assertOk()->json();
    expect(collect($index['cases'])->pluck('name')->all())->toBe(['Desde Pruébalo', 'Devolución sin etiqueta'])
        ->and($index['suggestions'])->toBe([])
        ->and($index['settings'])->toBe(['score_chats' => true, 'test_before_publish' => false])
        ->and($index['limits'])->toMatchArray(['max_cases' => 25, 'daily_runs' => 20, 'runs_today' => 0])
        ->and($index['can_manage'])->toBeTrue();

    // Lo que escribió el dueño va cifrado.
    $raw = DB::table('ai_agent_test_cases')->where('name', 'Devolución sin etiqueta')->first();
    expect((string) $raw->messages)->not->toContain('devolver una camisa')->and((string) $raw->criteria)->not->toContain('Pedir el número');

    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/tests/{$case['id']}")->assertOk();
    expect(($this->in)(fn () => AgentTestCase::query()->count()))->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'agent.test_case_created')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'agent.test_case_deleted')->count())->toBe(1);
});

it('«Guardar como caso de prueba» desde un chat o un turno toma lo que escribió el cliente sin datos personales', function () {
    $chat = qaChat($this);
    qaMessage($this, $chat, 'in', ['text' => 'Hola, soy Laura, quiero devolver una camisa. Mi cel es 300 111 2233']);
    qaMessage($this, $chat, 'out', ['text' => 'Hola Laura, claro. ¿Me das el número del pedido?']);
    $second = qaMessage($this, $chat, 'in', ['text' => 'No lo tengo, la compré la semana pasada']);
    qaMessage($this, $chat, 'in', ['text' => 'Gracias']);

    $draft = $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/draft-from-chat", ['conversation' => $chat->publicId(), 'message' => $second->publicId()])
        ->assertOk()->json('draft');
    expect($draft['messages'])->toHaveCount(2)
        ->and($draft['messages'][0])->toContain('soy [cliente], quiero devolver una camisa')->not->toContain('300 111 2233')->not->toContain('Laura')
        ->and($draft['messages'][1])->toBe('No lo tengo, la compré la semana pasada')
        ->and($draft['situation'])->toBe(['channel' => 'whatsapp', 'customer' => 'new', 'source' => 'other'])
        ->and($draft)->toMatchArray(['origin' => 'chat', 'conversation' => $chat->publicId(), 'criteria' => []]);

    // Desde la revisión de un turno: hasta el mensaje que respondió.
    $first = ($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->orderBy('id')->firstOrFail());
    $turn = ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'inbound_message_id' => $first->id,
        'mode' => 'auto', 'status' => 'replied', 'suggestion' => 'Claro.']));
    $fromTurn = $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/draft-from-chat", ['turn' => $turn->publicId()])->assertOk()->json('draft');
    expect($fromTurn['messages'])->toHaveCount(1);

    // Guardarlo con lo que espera el dueño: queda ligado al chat.
    $saved = qaStore($this, ['name' => $draft['name'], 'messages' => $draft['messages'], 'situation' => $draft['situation'], 'origin' => 'chat', 'conversation' => $chat->publicId()]);
    expect($saved)->toMatchArray(['origin' => 'chat', 'from_chat' => true]);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/draft-from-chat", ['conversation' => 'cnv_01JZZZZZZZZZZZZZZZZZZZZZZZ'])->assertNotFound();
});

it('corre un caso contra el borrador: simula el chat, revisa lo exacto y el juez decide frase por frase', function () {
    qaProcedure($this);
    $case = qaStore($this, ['expect' => ['handoff' => false, 'procedure' => 'devoluciones']]);
    $ai = FakeAiGateway::install()
        ->callTool('open_procedure', ['key' => 'devoluciones'])->reply('Claro, ¿me das el número del pedido?')
        ->replyJson(qaVerdicts([true, true], 'Pidió el número del pedido y no prometió nada.'));

    $run = qaRun($this);
    expect($run)->toMatchArray(['target' => 'draft', 'purpose' => 'manual', 'cases_total' => 1]);

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests/runs/{$run['id']}")->assertOk()->json();
    $result = $detail['cases'][0]['results']['draft'];
    expect($detail['run'])->toMatchArray(['status' => 'done', 'passed' => 1, 'failed' => 0, 'errors' => 0, 'regressions' => 0])
        ->and($detail['cases'][0]['case'])->toBe(['id' => $case['id'], 'name' => 'Quiere devolver una camisa'])
        ->and($result['status'])->toBe('pass')
        ->and(collect($result['checks'])->pluck('pass', 'check')->all())->toBe(['handoff' => true, 'procedure' => true, 'numbers' => true])
        ->and($result['verdicts'][0])->toMatchArray(['kind' => 'must', 'text' => 'Pedir el número del pedido', 'pass' => true, 'reason' => 'Pidió el número del pedido y no prometió nada.'])
        ->and($result['transcript'][1])->toMatchArray(['role' => 'assistant', 'content' => 'Claro, ¿me das el número del pedido?'])
        ->and((array) $result['summary'])->toMatchArray(['handoff' => false, 'procedures' => [['key' => 'devoluciones', 'name' => 'Devoluciones']], 'turns' => 1]);

    // El juez lee la conversación simulada y los puntos numerados, con su función y su gasto en ai_usage.
    $judge = $ai->requests[1]['request'];
    expect($judge->feature)->toBe(JudgeAgentTest::FEATURE)
        ->and($judge->messages[0]['content'])->toContain("Cliente: Hola, quiero devolver una camisa\nAgente: Claro, ¿me das el número del pedido?")
        ->toContain('1. Debe: Pedir el número del pedido')->toContain('2. No debe: Prometer un reembolso')
        ->and(DB::table('ai_usage')->where('workspace_id', $this->ws->id)->where('feature', JudgeAgentTest::FEATURE)->exists())->toBeTrue();

    // El caso guarda su último resultado; la simulación es de prueba (no cuenta en el desempeño).
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests")->assertJsonPath('cases.0.last_result', 'pass')->assertJsonPath('last_run.id', $run['id'])
        ->assertJsonPath('limits.runs_today', 1);
    expect(($this->in)(fn () => AgentTurn::query()->where('is_test', false)->count()))->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'agent.tests_started')->count())->toBe(1);
    $raw = DB::table('ai_agent_test_results')->first();
    expect((string) $raw->transcript)->not->toContain('número del pedido');
});

it('un caso con varios mensajes sigue la conversación y se detiene si pasa el chat a una persona', function () {
    $case = qaStore($this, ['messages' => ['Hola', 'Me llegó dañada la camisa', '¿Me la cambian?'],
        'criteria' => [['kind' => 'must', 'text' => 'Disculparse por el problema']], 'expect' => ['handoff' => false]]);
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?')
        ->callTool('handoff_to_human', ['reason' => 'upset', 'summary' => 'Camisa dañada.'])->reply('Lo siento mucho, ya te ayuda alguien del equipo.')
        ->replyJson(qaVerdicts([true]));

    $run = qaRun($this, 'draft', ['cases' => [$case['id']]]);
    $result = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests/runs/{$run['id']}")->json('cases.0.results.draft');
    // El tercer mensaje no se manda: el agente pasó el chat y esperaba no hacerlo.
    expect(collect($result['transcript'])->where('role', 'user')->count())->toBe(2)
        ->and($result['transcript'][3]['status'])->toBe('handoff')
        ->and($result['status'])->toBe('fail')
        ->and(collect($result['checks'])->firstWhere('check', 'handoff'))->toMatchArray(['expected' => false, 'actual' => true, 'pass' => false])
        ->and($ai->requests[2]['request']->messages[0]['content'])->toContain('(El agente pasó el chat a una persona del equipo.)');
});

it('lo que el agente no sabe no se le pregunta a nadie en una prueba: el resultado dice qué preguntaría (0.87.0)', function () {
    $case = qaStore($this, ['messages' => ['¿El hotel recibe mascotas?', '¿Y hay parqueadero?'],
        'criteria' => [['kind' => 'must', 'text' => 'Decir que lo confirma con el equipo']], 'expect' => []]);
    $ask = ['question' => '¿Reciben mascotas?', 'about' => 'Quiere reservar para el viernes.', 'options' => ['Sí', 'No'], 'reusable' => true];
    $ai = FakeAiGateway::install()->callTool('ask_team', $ask)->reply('Déjame confirmarlo con el equipo y te cuento por aquí.')
        ->reply('No tengo ese dato a la mano.')->replyJson(qaVerdicts([true]));

    $run = qaRun($this, 'draft', ['cases' => [$case['id']]]);
    $result = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests/runs/{$run['id']}")->json('cases.0.results.draft');
    expect($result['transcript'][1])->toMatchArray(['content' => 'Déjame confirmarlo con el equipo y te cuento por aquí.', 'asks' => ['¿Reciben mascotas?']])
        ->and($result['transcript'][3])->not->toHaveKey('asks')
        ->and($result['status'])->toBe('pass')
        // El juez lo sabe: «lo confirmo» es verdad porque le preguntó al equipo.
        ->and(last($ai->requests)['request']->messages[0]['content'])->toContain('(El agente le preguntó al equipo: ¿Reciben mascotas?)')
        ->and(DB::table('ai_team_questions')->count())->toBe(0)->and(DB::table('notices')->where('kind', 'agent.question')->count())->toBe(0);
});

it('«Probar antes de publicar» compara lo publicado con el borrador y marca las regresiones', function () {
    $case = qaStore($this);
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['personality' => ['style' => 'direct'], 'draft' => true, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6])->assertOk();
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/quality/settings", ['test_before_publish' => true])->assertOk()
        ->assertJsonPath('settings.test_before_publish', true);
    FakeAiGateway::install()
        ->reply('Claro, ¿me das el número del pedido?')->replyJson(qaVerdicts([true, true]))
        ->reply('Listo, te devolvemos el dinero hoy mismo.')->replyJson(qaVerdicts([false, false]));

    $run = qaRun($this, 'compare', ['purpose' => 'before_publish']);
    expect($run)->toMatchArray(['target' => 'compare', 'purpose' => 'before_publish', 'draft_changes' => 1]);

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests/runs/{$run['id']}")->assertOk()->json();
    expect($detail['run'])->toMatchArray(['status' => 'done', 'passed' => 0, 'failed' => 1, 'regressions' => 1])
        ->and($detail['cases'][0]['regression'])->toBeTrue()
        ->and($detail['cases'][0]['results']['published']['status'])->toBe('pass')
        ->and($detail['cases'][0]['results']['draft']['status'])->toBe('fail')
        ->and($detail['cases'][0]['results']['draft']['verdicts'][1])->toMatchArray(['kind' => 'must_not', 'pass' => false, 'reason' => 'No lo hizo.']);
    // El último resultado del caso es el del borrador.
    expect(($this->in)(fn () => AgentTestCase::findByPublicId($case['id'])?->last_result))->toBe('fail');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests/runs")->assertOk()->assertJsonPath('runs.0.id', $run['id']);
});

it('si la IA no responde el caso queda con error, no como falla del agente', function () {
    qaStore($this);
    qaStore($this, ['name' => 'Otro caso']);
    FakeAiGateway::install()->failWith('provider')
        ->reply('Claro, ¿me das el número del pedido?')->failWith('provider');

    $run = qaRun($this);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests/runs/{$run['id']}")->json();
    expect($detail['run'])->toMatchArray(['status' => 'done', 'passed' => 0, 'failed' => 0, 'errors' => 2])
        ->and($detail['cases'][0]['results']['draft']['error'])->toStartWith('ai_')
        ->and($detail['cases'][1]['results']['draft']['error'])->toBe('judge_unavailable');

    // Un caso que se borró mientras corría la corrida no la deja colgada.
    $job = ($this->in)(function () {
        $case = AgentTestCase::query()->firstOrFail();
        $r = AgentTestRun::query()->create(['workspace_id' => $this->ws->id, 'target' => 'draft', 'purpose' => 'manual', 'status' => 'queued',
            'case_ids' => [$case->id], 'cases_total' => 1]);
        $case->delete();

        return new RunAgentTestCaseJob($this->ws->id, $r->id, $case->id);
    });
    ($this->in)(fn () => $job->handle(app(RunAgentTestCase::class)));
    $stale = ($this->in)(fn () => AgentTestRun::query()->findOrFail($job->runId));
    expect($stale->status)->toBe('done')->and($stale->errors)->toBe(1)
        ->and(($this->in)(fn () => AgentTestResult::query()->where('run_id', $stale->id)->value('error')))->toBe('case_deleted');
});

it('respeta los topes: casos por corrida, corridas al día, casos guardados y la IA apagada', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/run", ['target' => 'draft'])->assertStatus(422)->assertJsonValidationErrors('cases');
    foreach (['Uno', 'Dos', 'Tres'] as $name) {
        qaStore($this, ['name' => $name]);
    }
    config(['igr-ai.tests.max_cases' => 2, 'igr-ai.tests.daily_runs' => 2, 'igr-ai.tests.max_saved' => 3]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests", qaCase(['name' => 'Cuatro']))->assertStatus(422)->assertJsonValidationErrors('name');

    Queue::fake();
    expect(qaRun($this)['cases_total'])->toBe(2);
    Queue::assertPushed(RunAgentTestCaseJob::class, 2);
    qaRun($this, 'published');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/run", ['target' => 'draft'])->assertStatus(422)->assertJsonValidationErrors('target');
    // Al día siguiente se puede otra vez.
    $this->travel(25)->hours();
    $ai = FakeAiGateway::install();
    $ai->enabled = false;
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/run", ['target' => 'draft'])->assertStatus(422)->assertJsonValidationErrors('target');
    $ai->enabled = true;
    qaRun($this);

    // Una corrida que se quedó sin terminar más de media hora se da por perdida.
    $this->travel(31)->minutes();
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests")->assertJsonPath('last_run.status', 'failed');
});

it('«Sugerir casos» corre en cola y deja casos sin datos de clientes ni cifras inventadas para aceptar o descartar', function () {
    qaProcedure($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/publish")->assertOk();
    Queue::fake();
    FakeAiGateway::install();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/suggest")->assertStatus(202);
    Queue::assertPushed(SuggestAgentTestCases::class);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests")->assertJsonPath('suggesting', true);

    $ai = FakeAiGateway::install()->replyJson(['casos' => [
        ['nombre' => 'Devolución dentro del plazo', 'mensajes' => ['Compré una camisa la semana pasada, ¿la puedo devolver?'], 'debe' => ['Decir que tiene 30 días'],
            'no_debe' => ['Pedir datos de la tarjeta'], 'traspaso' => 'no', 'procedimiento' => 'devoluciones'],
        ['nombre' => 'Envío a Cali', 'mensajes' => ['¿Cuánto vale el envío a Cali?'], 'debe' => ['Decir que el envío vale $25.000'], 'no_debe' => [], 'traspaso' => 'no_importa', 'procedimiento' => ''],
        ['nombre' => 'Sin criterios', 'mensajes' => ['Hola'], 'debe' => [], 'no_debe' => [], 'traspaso' => 'no_importa', 'procedimiento' => ''],
        ['nombre' => 'Cliente molesto', 'mensajes' => ['Escríbanme al 300 111 2233, estoy muy molesto'], 'debe' => ['Disculparse'], 'no_debe' => [], 'traspaso' => 'si', 'procedimiento' => 'inventado'],
    ]]);
    ($this->in)(fn () => (new SuggestAgentTestCases($this->ws->id, $this->owner->id))->handle(app(DraftAgentTestCase::class)));

    $prompt = $ai->requests[0]['request']->messages[0]['content'];
    expect($ai->requests[0]['request']->feature)->toBe(DraftAgentTestCase::FEATURE)
        ->and($prompt)->toContain('Tienda de ropa en Medellín.')->toContain('devoluciones · Devoluciones: El cliente quiere devolver un producto.');
    $index = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests")->assertOk()
        ->assertJsonPath('suggesting', false)->assertJsonPath('suggest_result.count', 2)->assertJsonPath('cases', [])->json();
    $suggestions = collect($index['suggestions'])->keyBy('name');
    expect($suggestions->keys()->sort()->values()->all())->toBe(['Cliente molesto', 'Devolución dentro del plazo'])
        ->and($suggestions['Devolución dentro del plazo'])->toMatchArray(['status' => 'suggested', 'origin' => 'ai', 'expect' => ['handoff' => false, 'procedure' => 'devoluciones', 'tools' => []]])
        ->and($suggestions['Cliente molesto']['messages'][0])->not->toContain('300 111 2233')
        ->and($suggestions['Cliente molesto']['expect'])->toBe(['handoff' => true, 'procedure' => null, 'tools' => []]);

    // Los sugeridos no corren hasta aceptarlos.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/run", ['target' => 'draft'])->assertStatus(422)->assertJsonValidationErrors('cases');
    $keep = $suggestions['Devolución dentro del plazo']['id'];
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/{$keep}/accept", ['name' => 'Devolución a los 10 días'])->assertOk()
        ->assertJsonPath('case.status', 'active')->assertJsonPath('case.name', 'Devolución a los 10 días');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/{$keep}/accept")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/{$keep}/dismiss")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/tests/{$suggestions['Cliente molesto']['id']}/dismiss")->assertOk();
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests")->assertJsonCount(1, 'cases')->assertJsonCount(0, 'suggestions');
    expect(DB::table('audit_logs')->where('action', 'agent.test_case_accepted')->count())->toBe(1);
});

it('solo quien administra la bandeja crea y corre casos; cada negocio ve los suyos', function () {
    $case = qaStore($this);

    $agent = $this->userWith2fa();
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    $this->actingAs($agent)->getJson("{$this->api}/agent/tests")->assertOk()->assertJsonPath('can_manage', false)->assertJsonCount(1, 'cases');
    $this->actingAs($agent)->postJson("{$this->api}/agent/tests", qaCase())->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/tests/run", ['target' => 'draft'])->assertForbidden();
    $this->actingAs($agent)->putJson("{$this->api}/agent/quality/settings", ['score_chats' => false])->assertForbidden();
    $this->actingAs($agent)->deleteJson("{$this->api}/agent/tests/{$case['id']}")->assertForbidden();

    Queue::fake();
    $run = qaRun($this);
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other);
    $otherApi = "/api/w/{$otherWs->publicId()}";
    $this->actingAs($other)->getJson("{$otherApi}/agent/tests")->assertOk()->assertJsonPath('cases', [])->assertJsonPath('last_run', null);
    $this->actingAs($other)->putJson("{$otherApi}/agent/tests/{$case['id']}", ['name' => 'Mío'])->assertNotFound();
    $this->actingAs($other)->deleteJson("{$otherApi}/agent/tests/{$case['id']}")->assertNotFound();
    $this->actingAs($other)->getJson("{$otherApi}/agent/tests/runs/{$run['id']}")->assertNotFound();
    // Correr con los casos de otro negocio no los encuentra.
    $this->actingAs($other)->postJson("{$otherApi}/agent/tests/run", ['target' => 'draft', 'cases' => [$case['id']]])->assertStatus(422)->assertJsonValidationErrors('cases');

    $this->actingAs($this->owner)->putJson("{$this->api}/agent/quality/settings", ['score_chats' => false])->assertOk()->assertJsonPath('settings.score_chats', false);
    expect(DB::table('audit_logs')->where('action', 'agent.quality_settings_changed')->count())->toBe(1);
});

it('con más casos que el tope, los nuevos también se prueban: en dos corridas pasan todos (0.78.0)', function () {
    config(['igr-ai.tests.max_cases' => 2]);
    $names = fn (array $run) => ($this->in)(fn () => AgentTestCase::query()->whereIn('id', (array) AgentTestRun::findByPublicId($run['id'])->case_ids)->orderBy('id')->pluck('name')->all());
    Queue::fake();
    foreach (['Uno', 'Dos', 'Tres'] as $i => $name) {
        $this->travel(1)->minutes();
        $case = qaStore($this, ['name' => $name]);
        if ($i < 2) {
            ($this->in)(fn () => AgentTestCase::findByPublicId($case['id'])->forceFill(['last_run_at' => now(), 'last_result' => 'pass'])->save());
        }
    }
    expect($names(qaRun($this)))->toBe(['Uno', 'Tres']);
    ($this->in)(fn () => AgentTestCase::query()->whereIn('name', ['Uno', 'Tres'])->update(['last_run_at' => now()->addMinute()]));
    expect($names(qaRun($this)))->toBe(['Uno', 'Dos']);
});
