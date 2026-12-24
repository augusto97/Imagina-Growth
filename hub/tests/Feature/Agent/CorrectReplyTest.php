<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\RunAgentTestCaseJob;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellCorrectionResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * «Corregir» sin salir del chat (0.87.0, docs/diseno/agente-pregunta-equipo.md §6): la persona escribe qué debió responder, ve el antes y
 * el después, lo aplica, queda una prueba y se comprueba que nada empeoró, con «Deshacer». Comprobar gasta IA: nada corre sin pedirlo.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(function () {
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
            'profile' => ['about' => 'Tienda de pinturas en Bogotá.', 'shipping' => 'Enviamos solo a Bogotá.'],
            'instruction_sections' => [['key' => 'saludo', 'title' => 'Saludo', 'body' => 'Saluda por el nombre.']],
            'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
        $this->account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']);
        $this->contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'last_name' => 'Gómez', 'phone' => '+573001112233']);
        $this->chat = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]);
    });
    $this->message = fn (string $direction, string $text) => ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $direction, 'kind' => 'service', 'source_type' => $direction === 'in' ? 'inbox' : 'agent',
        'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->chat->id,
    ]));
    ($this->message)('out', 'Hola Laura, ¿en qué te ayudo?');
    ($this->message)('in', 'Soy Laura Gómez. ¿Hacen envíos a Cali?');
    $this->inbound = ($this->message)('in', 'Es para el sábado');
    $this->reply = ($this->message)('out', 'Hola Laura, no hacemos envíos a Cali.');
    $this->turn = ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'inbound_message_id' => $this->inbound->id,
        'reply_message_id' => $this->reply->id, 'mode' => 'auto', 'is_test' => false, 'status' => 'replied']));
    $this->url = "{$this->api}/agent/turns/{$this->turn->publicId()}/correction";
    $this->say = fn (string $text, array $extra = [], $who = null) => $this->actingAs($who ?? $this->owner)->postJson($this->url, ['text' => $text] + $extra);
    $this->step = fn (string $id, string $step, array $body = [], $who = null) => $this->actingAs($who ?? $this->owner)->postJson("{$this->url}/{$id}/{$step}", $body);
});

/** Lo que propone la IA: los cambios que se le dicen. */
function correctionPlan(array ...$changes): array
{
    return ['respuesta' => 'Lo corrijo.', 'siguiente_pregunta' => '',
        'cambios' => array_map(fn (array $c) => $c + ['accion' => 'crear', 'item' => '', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => ''], $changes)];
}

/** El veredicto del juez para una prueba de una sola frase. */
function correctionVerdict(bool $ok, string $why = 'Lo dijo en su respuesta.'): array
{
    return ['veredictos' => [['indice' => 1, 'cumple' => $ok, 'motivo' => $why]]];
}

/** Otra prueba que ya tenía el negocio, con cómo salió la última vez. */
function correctionCase($test, string $name, ?string $last): AgentTestCase
{
    return ($test->in)(function () use ($test, $name, $last) {
        $case = AgentTestCase::query()->create(['workspace_id' => $test->ws->id, 'name' => $name, 'messages' => ["Pregunta de {$name}"], 'criteria' => [['kind' => 'must', 'text' => "Responder {$name}"]],
            'situation' => null, 'expect' => null, 'status' => 'active', 'origin' => 'own', 'last_result' => $last, 'last_run_at' => $last !== null ? now()->subDays(2) : null]);
        if ($last !== null) {
            $run = AgentTestRun::query()->forceCreate(['workspace_id' => $test->ws->id, 'target' => 'published', 'purpose' => 'manual', 'status' => 'done', 'case_ids' => [$case->id], 'cases_total' => 1, 'created_at' => now()->subDays(2)]);
            DB::table('ai_agent_test_results')->insert(['id' => strtolower((string) Str::ulid(now()->subDays(2))), 'workspace_id' => $test->ws->id, 'run_id' => $run->id, 'case_id' => $case->id,
                'target' => 'published', 'status' => $last, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
        }

        return $case;
    });
}

it('corrige, guarda la prueba, comprueba que nada empeoró y deja todo como estaba al deshacer', function () {
    correctionCase($this, 'garantía', 'pass');
    // Lo que estaba entrenando en la otra pantalla sigue abierto.
    $training = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'free'])->assertCreated()->json('data.id');

    $ai = FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'faq', 'pregunta' => '¿Hacen envíos a Cali?', 'texto' => 'Sí, enviamos a Cali con Servientrega.']));
    $res = ($this->say)('Sí enviamos a Cali con Servientrega.')->assertCreated();
    $message = $res->json('message');
    expect($message['change_status'])->toBe('pending')
        ->and($message['changes'][0])->toMatchArray(['op' => 'create', 'type' => 'faq', 'question' => '¿Hacen envíos a Cali?', 'before' => null, 'after' => 'Sí, enviamos a Cali con Servientrega.'])
        ->and($res->json('can_manage'))->toBeTrue()
        ->and($res->json('tests'))->toBe(['others' => 1, 'own' => false, 'per_run' => 25, 'runs_left' => 20, 'ai' => true]);
    // La IA lee todo lo que escribió seguido la persona, sin su nombre, y que se corrige desde el chat.
    $prompt = $ai->requests[0]['request']->messages[0]['content'];
    expect($prompt)->toContain("¿Hacen envíos a Cali?\nEs para el sábado")->toContain('no hacemos envíos a Cali')->not->toContain('Laura')->toContain('está atendiendo ese chat');
    // Nada cambió todavía y la conversación de «Entrenar» sigue siendo la suya.
    expect(($this->in)(fn () => KnowledgeSource::query()->count()))->toBe(0);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/training")->assertOk()->assertJsonPath('data.id', $training);

    $ai = FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'envíos a Cali'])->reply('¡Claro! ¿Qué necesitas?')->reply('Sí, enviamos a Cali con Servientrega.')->replyJson(correctionVerdict(true))
        ->reply('La garantía es de un año.')->replyJson(correctionVerdict(true));
    $state = ($this->step)($message['id'], 'apply', ['save_test' => true, 'check' => true])->assertOk()->json();
    expect($state['problems'])->toBe([])
        ->and($state['correction'])->toMatchArray(['status' => 'applied', 'mine' => true, 'by' => $this->owner->name, 'can_undo' => true])
        ->and($state['correction']['changes'][0]['after'])->toBe('Sí, enviamos a Cali con Servientrega.')
        ->and($state['correction']['check'])->toMatchArray(['status' => 'done', 'total' => 2, 'done' => 2, 'broken' => [], 'still' => [], 'first' => [], 'errors' => 0])
        ->and($state['correction']['check']['own'])->toBe(['status' => 'pass', 'reply' => 'Sí, enviamos a Cali con Servientrega.', 'why' => null]);

    // La prueba: ese chat hasta ese mensaje, sin su nombre, y lo que debía responder. Primero corre la de esta respuesta.
    $case = ($this->in)(fn () => AgentTestCase::query()->where('origin', 'chat')->sole());
    expect($case->name)->toBe('Es para el sábado')->and($case->messages[0])->toContain('¿Hacen envíos a Cali?')->not->toContain('Laura')
        ->and($case->criteria)->toBe([['kind' => 'must', 'text' => 'Responder de acuerdo con esto: «Sí enviamos a Cali con Servientrega.»']])
        ->and($case->source_conversation_id)->toBe($this->chat->id)
        ->and(($this->in)(fn () => AgentTestRun::query()->where('purpose', 'correction')->sole()->case_ids[0]))->toBe($case->id);
    // Lo recién guardado ya se puede encontrar.
    expect(($this->in)(fn () => KnowledgeChunk::query()->count()))->toBe(1);
    // El mensaje del chat lo dice, y lo que respondió quedó como equivocado.
    $row = fn () => collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->assertOk()->json('messages'))->firstWhere('id', $this->reply->publicId());
    expect($row()['ai_turn'])->toBe($this->turn->publicId())->and($row()['ai_fix'])->toBe('applied')->and(($this->in)(fn () => $this->turn->refresh()->review_status))->toBe('wrong');
    $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonPath('correction.id', $message['id']);

    $undone = ($this->step)($message['id'], 'undo')->assertOk()->json('correction');
    expect($undone)->toMatchArray(['status' => 'undone', 'undone_by' => $this->owner->name, 'can_undo' => false, 'test' => null, 'check' => null])
        ->and($undone['changes'][0]['after'])->toBe('Sí, enviamos a Cali con Servientrega.')
        ->and(($this->in)(fn () => [KnowledgeSource::query()->count(), KnowledgeChunk::query()->count(), AgentTestCase::query()->where('origin', 'chat')->count()]))->toBe([0, 0, 0])
        ->and(($this->in)(fn () => $this->turn->refresh()->only(['review_status', 'flagged', 'reviewed_by'])))->toBe(['review_status' => null, 'flagged' => false, 'reviewed_by' => null])
        ->and($row()['ai_fix'])->toBeNull();
    $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonPath('correction', null);
    ($this->step)($message['id'], 'undo')->assertNotFound();
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->whereIn('action', ['agent.reply_corrected', 'agent.correction_undone'])->count())->toBe(2);
});

it('dice cuál empeoró y no le echa la culpa de las que ya fallaban o nunca se habían probado', function () {
    foreach (['garantía' => 'pass', 'horario' => 'fail', 'parqueadero' => null] as $name => $last) {
        correctionCase($this, $name, $last);
    }
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Di siempre que enviamos a Cali.']));
    $id = ($this->say)('Sí enviamos a Cali.')->assertCreated()->json('message.id');

    $ai = FakeAiGateway::install();
    // La de esta respuesta: dos mensajes del cliente. Las demás, de la que nunca corrió a la que llevan más tiempo.
    $ai->reply('Hola.')->reply('No sé.')->replyJson(correctionVerdict(false, 'No dijo que envían a Cali.'));
    foreach (range(1, 3) as $i) {
        $ai->reply('Enviamos a Cali.')->replyJson(correctionVerdict(false, 'No respondió lo que se le preguntó.'));
    }
    $check = ($this->step)($id, 'apply', ['save_test' => true, 'check' => true])->assertOk()->json('correction.check');
    expect($check['own'])->toBe(['status' => 'fail', 'reply' => 'No sé.', 'why' => ['text' => 'Responder de acuerdo con esto: «Sí enviamos a Cali.»', 'kind' => 'must', 'reason' => 'No dijo que envían a Cali.']])
        ->and(array_column($check['broken'], 'name'))->toBe(['garantía'])
        ->and($check['broken'][0]['before_at'])->toBe(now()->subDays(2)->toIso8601String())
        ->and($check['broken'][0]['why']['reason'])->toBe('No respondió lo que se le preguntó.')
        ->and(array_column($check['still'], 'name'))->toBe(['horario'])
        ->and(array_column($check['first'], 'name'))->toBe(['parqueadero']);

    // Comprobar otra vez compara con lo de antes de la corrección, no con lo que acaba de fallar.
    $this->travel(5)->minutes();
    $ai = FakeAiGateway::install()->reply('Hola.')->reply('Sí, enviamos a Cali.')->replyJson(correctionVerdict(true));
    foreach (range(1, 3) as $i) {
        $ai->reply('No sé.')->replyJson(correctionVerdict(false));
    }
    $again = ($this->step)($id, 'check')->assertStatus(202)->json('correction.check');
    expect($again['own']['status'])->toBe('pass')->and(array_column($again['broken'], 'name'))->toBe(['garantía']);
});

it('si quien comprueba se fue del chat y algo salió mal, le llega a la campana', function () {
    correctionCase($this, 'garantía', 'pass');
    $notices = fn () => ($this->in)(fn () => Notice::query()->where('kind', 'agent.knowledge')->orderBy('id')->get());
    $tell = fn (AgentTestRun $run) => ($this->in)(fn () => (new TellCorrectionResult($this->ws->id, $run->id))->handle());
    $correct = function (bool $own, bool $other, bool $stays = false) use ($tell) {
        FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Di siempre que enviamos a Cali.']));
        $id = ($this->say)('Sí enviamos a Cali.')->assertCreated()->json('message.id');
        FakeAiGateway::install()->reply('Hola.')->reply('Sí, a Cali.')->replyJson(correctionVerdict($own))->reply('Un año.')->replyJson(correctionVerdict($other));
        // Corren mientras se responde: la persona todavía no ha visto nada.
        Queue::fake([TellCorrectionResult::class]);
        ($this->step)($id, 'apply', ['save_test' => true, 'check' => true])->assertOk()->assertJsonPath('correction.check.status', 'done');
        Queue::assertPushed(TellCorrectionResult::class, fn (TellCorrectionResult $job) => $job->delay === TellCorrectionResult::WAIT_SECONDS);
        $run = ($this->in)(fn () => AgentTestRun::query()->where('purpose', 'correction')->orderByDesc('id')->firstOrFail());
        $stays || Cache::forget('ws:'.$this->ws->id.':agent-correction-seen:'.$run->id.':'.$this->owner->id);
        $tell($run);
        // Sin avisar dos veces por lo mismo.
        $tell($run);

        return [$id, $run];
    };

    // Lo vio en la misma ventana, o todo quedó bien: no hace falta decirlo.
    $correct(false, false, true);
    $this->travel(5)->minutes();
    $correct(true, true);
    expect($notices())->toHaveCount(0);

    // Ahora falla otra. El enlace abre esa misma corrección en el chat.
    $this->travel(5)->minutes();
    [$id, $run] = $correct(true, false);
    expect($notices())->toHaveCount(1)
        ->and($notices()[0]->user_id)->toBe($this->owner->id)
        ->and($notices()[0]->title)->toBe('Con tu corrección ahora falla otra prueba: «garantía»')
        ->and($notices()[0]->url)->toEndWith("bandeja/{$this->chat->publicId()}?correccion={$this->turn->publicId()}");

    // Si la deshizo mientras tanto, ya no importa.
    ($this->step)($id, 'undo')->assertOk();
    ($this->in)(fn () => Notice::query()->delete());
    Cache::flush();
    $tell($run);
    expect($notices())->toHaveCount(0);

    $this->travel(5)->minutes();
    $correct(false, true);
    expect($notices()->pluck('title')->all())->toBe(['La IA todavía no responde como la corregiste']);
});

it('«Solo aplicar» no gasta IA; después se puede comprobar', function () {
    FakeAiGateway::install()->replyJson(correctionPlan(['accion' => 'editar', 'item' => 'r2', 'texto' => 'Enviamos a Bogotá y a Cali.']));
    $res = ($this->say)('También enviamos a Cali.')->assertCreated()->json('message');
    expect($res['changes'][0])->toMatchArray(['op' => 'edit', 'type' => 'profile', 'before' => 'Enviamos solo a Bogotá.', 'after' => 'Enviamos a Bogotá y a Cali.']);

    $ai = FakeAiGateway::install();
    $state = ($this->step)($res['id'], 'apply', ['save_test' => true])->assertOk()->json('correction');
    expect($ai->requests)->toBe([])->and($state['check'])->toBeNull()->and($state['test']['name'])->toBe('Es para el sábado')
        // Para decir antes cuántas correría «Comprobar».
        ->and($state['tests'])->toBe(['others' => 0, 'own' => true, 'per_run' => 25, 'runs_left' => 20, 'ai' => true])
        ->and($state['changes'][0]['before'])->toBe('Enviamos solo a Bogotá.')
        ->and(AgentSettings::current($this->ws->id)->profileTexts()['shipping'])->toBe('Enviamos a Bogotá y a Cali.');

    // Dos clics seguidos no la corren dos veces.
    Queue::fake();
    $first = ($this->step)($res['id'], 'check')->assertStatus(202)->json('correction.check');
    expect($first)->toMatchArray(['status' => 'running', 'total' => 1, 'done' => 0])->and($first['own'])->toBe(['status' => 'waiting', 'reply' => null, 'why' => null]);
    $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonPath('correction.tests', null);
    ($this->step)($res['id'], 'check')->assertStatus(202)->assertJsonPath('correction.check.id', $first['id']);
    Queue::assertPushed(RunAgentTestCaseJob::class, 1);

    // Al deshacer mientras corre, no gasta más.
    ($this->step)($res['id'], 'undo')->assertOk();
    expect(($this->in)(fn () => AgentTestRun::query()->sole()->status))->toBe('failed')
        ->and(AgentSettings::current($this->ws->id)->profileTexts()['shipping'])->toBe('Enviamos solo a Bogotá.');
});

it('deshacer trae de vuelta lo que cambió, lo que borró y la regla que ya existía', function () {
    [$faq, $gone, $rule, $other] = ($this->in)(function () {
        $faq = fn (string $q, string $a) => KnowledgeSource::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'faq', 'title' => $q, 'question' => $q, 'body' => $a, 'status' => 'ready', 'created_by' => $this->owner->id]);
        $lesson = fn (string $text, string $status) => AgentLesson::query()->create(['workspace_id' => $this->ws->id, 'lesson' => $text, 'kind' => 'behavior', 'status' => $status, 'source' => 'manual', 'lesson_hash' => AgentLessons::hash($text), 'times' => 1, 'example' => ['customer' => 'Hola']]);

        return [$faq('¿Envían a Cali?', 'No.'), $faq('¿Y a Pasto?', 'Tampoco.'), $lesson('Despídete con amabilidad.', 'active'), $lesson('Ofrece siempre el envío a Cali.', 'dismissed')];
    });
    $draftBefore = ($this->in)(fn () => AgentSettings::current($this->ws->id)->instructionSections());
    FakeAiGateway::install()->replyJson(correctionPlan(
        ['accion' => 'editar', 'item' => 'r3', 'texto' => 'Saluda por el nombre y ofrece ayuda.'],
        ['accion' => 'crear', 'destino' => 'regla', 'texto' => 'Ofrece siempre el envío a Cali.'],
        ['accion' => 'borrar', 'item' => 'r4'],
        ['accion' => 'editar', 'item' => 'r5', 'texto' => 'Sí, con Servientrega.'],
        ['accion' => 'borrar', 'item' => 'r6'],
        ['accion' => 'crear', 'destino' => 'ficha', 'campo_ficha' => 'returns', 'texto' => 'Cambios en 30 días.'],
    ));
    $message = ($this->say)('Sí enviamos a Cali. Cambios en 30 días.')->assertCreated()->json('message');
    expect(array_map(fn ($c) => $c['op'].' '.$c['type'], $message['changes']))->toBe(['edit instructions', 'create rule', 'delete rule', 'edit faq', 'delete faq', 'create profile']);
    ($this->step)($message['id'], 'apply')->assertOk();
    ($this->in)(function () use ($faq, $gone, $rule, $other) {
        expect($faq->refresh()->body)->toBe('Sí, con Servientrega.')->and(KnowledgeSource::query()->find($gone->id))->toBeNull()
            ->and($rule->refresh()->status)->toBe('dismissed')->and($other->refresh()->only(['status', 'times']))->toBe(['status' => 'active', 'times' => 2])
            ->and(AgentSettings::current($this->ws->id)->profileTexts())->toHaveKey('returns');
    });

    $this->travel(1)->hours();
    ($this->step)($message['id'], 'undo')->assertOk();
    ($this->in)(function () use ($faq, $gone, $rule, $other, $draftBefore) {
        $back = KnowledgeSource::query()->findOrFail($gone->id);
        expect($faq->refresh()->body)->toBe('No.')
            ->and($back->only(['question', 'body', 'created_by', 'status']))->toBe(['question' => '¿Y a Pasto?', 'body' => 'Tampoco.', 'created_by' => $this->owner->id, 'status' => 'ready'])
            ->and($back->created_at?->equalTo($gone->created_at))->toBeTrue()
            ->and(KnowledgeChunk::query()->where('source_id', $gone->id)->count())->toBe(1)
            ->and($rule->refresh()->only(['status', 'example']))->toBe(['status' => 'active', 'example' => ['customer' => 'Hola']])
            ->and($other->refresh()->only(['status', 'times']))->toBe(['status' => 'dismissed', 'times' => 1])
            ->and(AgentSettings::current($this->ws->id)->profileTexts())->not->toHaveKey('returns')
            ->and(AgentSettings::current($this->ws->id)->instructionSections())->toBe($draftBefore)
            ->and(AgentConfig::changes($this->ws->id))->toBe([]);
    });
});

it('no deshace si alguien cambió después lo mismo, y dice qué', function () {
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'faq', 'pregunta' => '¿Hacen envíos a Cali?', 'texto' => 'Sí, a Cali también.'], ['destino' => 'regla', 'texto' => 'Ofrece el envío.']));
    $id = ($this->say)('Sí enviamos a Cali.')->assertCreated()->json('message.id');
    ($this->step)($id, 'apply', ['save_test' => true])->assertOk();
    ($this->in)(fn () => KnowledgeSource::query()->sole()->update(['body' => 'Sí, los lunes.']));

    ($this->step)($id, 'undo')->assertStatus(422)->assertJsonPath('errors.undo.0', 'No se puede deshacer: alguien cambió después «¿Hacen envíos a Cali?». Cámbialo a mano o corrige la respuesta otra vez.');
    expect(($this->in)(fn () => [AgentLesson::query()->count(), AgentTestCase::query()->count(), KnowledgeSource::query()->sole()->body]))->toBe([1, 1, 'Sí, los lunes.']);
});

it('quien no administra el agente la manda a revisión y ve cuándo se aplicó', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Di que enviamos a Cali.']));
    $res = ($this->say)('Sí enviamos a Cali.', [], $agent)->assertCreated()->json();
    expect($res['can_manage'])->toBeFalse()->and($res['tests'])->toBeNull();

    // Aunque pida guardar la prueba y comprobar, eso es de quien administra.
    $state = ($this->step)($res['message']['id'], 'apply', ['save_test' => true, 'check' => true], $agent)->assertOk()->json('correction');
    expect($state)->toMatchArray(['status' => 'sent', 'mine' => true, 'can_undo' => false, 'test' => null, 'check' => null])
        ->and(($this->in)(fn () => [AgentLesson::query()->count(), AgentTestCase::query()->count()]))->toBe([0, 0]);
    ($this->step)($res['message']['id'], 'undo', [], $agent)->assertForbidden();
    ($this->step)($res['message']['id'], 'check', [], $agent)->assertForbidden();

    $proposal = ($this->in)(fn () => AgentProposal::query()->sole());
    expect($proposal->summary)->toBe($agent->name.' corrigió una respuesta desde el chat.');
    $row = fn () => collect($this->actingAs($agent)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->assertOk()->json('messages'))->firstWhere('id', $this->reply->publicId());
    expect($row()['ai_fix'])->toBe('sent');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$proposal->publicId()}/apply", ['option' => 0])->assertOk();
    expect($row()['ai_fix'])->toBe('applied');
    // La aplicó otra pantalla: aquí no se puede deshacer.
    $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonPath('correction.status', 'applied')->assertJsonPath('correction.by', $agent->name)->assertJsonPath('correction.can_undo', false);

    // Otra persona que atiende ve quién y cuándo, no los cambios.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $viewer->id])->save());
    $this->actingAs($viewer)->getJson($this->url)->assertOk()->assertJsonPath('correction.mine', false)->assertJsonPath('correction.changes', []);
});

it('al deshacer no revive una corrección de antes que ya se había descartado', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Di que enviamos a Cali.']));
    ($this->step)(($this->say)('Sí enviamos a Cali.', [], $agent)->assertCreated()->json('message.id'), 'apply', [], $agent)->assertOk();
    $proposal = ($this->in)(fn () => AgentProposal::query()->sole());
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$proposal->publicId()}/dismiss")->assertOk();

    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Enviamos a Cali por $12.000.']));
    $mine = ($this->say)('Sí, vale $12.000.')->assertCreated()->json('message.id');
    ($this->step)($mine, 'apply')->assertOk();
    ($this->step)($mine, 'undo')->assertOk()->assertJsonPath('fix', null);
    $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonPath('correction', null);
});

it('corregir otra vez la misma respuesta cambia su prueba, no crea otra', function () {
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'faq', 'pregunta' => '¿Hacen envíos a Cali?', 'texto' => 'Sí, vale $12.000.']));
    $first = ($this->say)('Sí, vale $12.000.')->assertCreated()->json('message.id');
    ($this->step)($first, 'apply', ['save_test' => true])->assertOk();
    ($this->in)(function () {
        $case = AgentTestCase::query()->sole();
        $case->update(['criteria' => [...$case->criteria, ['kind' => 'must_not', 'text' => 'Prometer que llega el sábado']]]);
    });

    FakeAiGateway::install()->replyJson(correctionPlan(['accion' => 'editar', 'item' => 'r4', 'texto' => 'Sí, vale $14.000 con Servientrega.']));
    $res = ($this->say)('Sí, vale $14.000 con Servientrega.')->assertCreated()->json();
    expect($res['tests'])->toMatchArray(['others' => 0, 'own' => true]);
    // Cambió la propuesta antes de aplicarla: la prueba pide lo que quedó, no lo que escribió primero.
    ($this->step)($res['message']['id'], 'apply', ['save_test' => true, 'edits' => [0 => ['text' => 'Sí, vale $15.000 con Servientrega.']]])->assertOk();
    $criteria = fn () => ($this->in)(fn () => array_column(AgentTestCase::query()->sole()->criteria, 'text'));
    expect($criteria())->toBe(['Responder de acuerdo con esto: «Sí, vale $15.000 con Servientrega.»', 'Prometer que llega el sábado']);

    // Deshacer la segunda deja la primera, que también se puede deshacer; la prueba que alguien completó se queda.
    ($this->step)($res['message']['id'], 'undo')->assertOk()->assertJsonPath('fix', 'applied');
    expect($criteria())->toBe(['Responder de acuerdo con esto: «Sí, vale $12.000.»', 'Prometer que llega el sábado']);
    $this->actingAs($this->owner)->getJson($this->url)->assertJsonPath('correction.id', $first)->assertJsonPath('correction.can_undo', true);
    ($this->step)($first, 'undo')->assertOk()->assertJsonPath('fix', null);
    expect(($this->in)(fn () => [KnowledgeSource::query()->count(), AgentTestCase::query()->count()]))->toBe([0, 1]);
});

it('si la prueba no se puede guardar o correr, la corrección se aplica igual y lo dice', function () {
    config(['igr-ai.tests.max_saved' => 1, 'igr-ai.tests.daily_runs' => 1, 'igr-ai.learning.max_active' => 0]);
    correctionCase($this, 'garantía', 'pass');
    ($this->in)(fn () => AgentTestRun::query()->create(['workspace_id' => $this->ws->id, 'target' => 'published', 'purpose' => 'manual', 'status' => 'done', 'case_ids' => [], 'cases_total' => 0]));
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Di que enviamos a Cali.']));
    $res = ($this->say)('Sí enviamos a Cali.')->assertCreated();
    expect($res->json('tests.runs_left'))->toBe(0);

    $done = ($this->step)($res->json('message.id'), 'apply', ['save_test' => true, 'check' => true])->assertOk()->json();
    expect($done['correction']['status'])->toBe('applied')->and(array_keys($done['problems']))->toBe(['rule', 'test', 'check'])
        ->and($done['problems']['rule'])->toContain('esta quedó esperando')
        ->and($done['problems']['test'])->toContain('Ya tienes 1 casos de prueba')
        ->and($done['problems']['check'])->toContain('Ya corriste las pruebas');
});

it('si la IA necesita un dato lo pregunta, y escribirlo de otra forma descarta la propuesta de antes', function () {
    FakeAiGateway::install()->replyJson(['respuesta' => 'Entendido.', 'cambios' => [], 'siguiente_pregunta' => '¿Con qué transportadora?']);
    $asked = ($this->say)('Sí enviamos a Cali.')->assertCreated()->json('message');
    expect($asked['change_status'])->toBeNull()->and($asked['text'])->toContain('¿Con qué transportadora?');

    $ai = FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Enviamos a Cali con Servientrega.']) + []);
    $first = ($this->say)('Con Servientrega.', ['after' => $asked['id']])->assertCreated()->json('message');
    expect($ai->requests[0]['request']->messages[0]['content'])->toContain('Equipo: Sí enviamos a Cali.')->toContain('Equipo: Con Servientrega.');

    FakeAiGateway::install()->replyJson(['respuesta' => 'Listo.', 'siguiente_pregunta' => '¿Algo más?'] + correctionPlan(['destino' => 'regla', 'texto' => 'Enviamos a Cali y a Palmira.']));
    $second = ($this->say)('Enviamos a Cali y a Palmira.', ['after' => $first['id']])->assertCreated()->json('message');
    // Con el cambio listo no sigue preguntando.
    expect($second['text'])->toBe('Listo.');
    ($this->in)(function () {
        expect(AgentTraining::query()->count())->toBe(1)
            ->and(AgentTrainingMessage::query()->whereNotNull('change_status')->orderBy('id')->pluck('change_status')->all())->toBe(['dismissed', 'pending']);
    });
    ($this->step)($second['id'], 'apply', ['save_test' => true])->assertOk();
    expect(($this->in)(fn () => AgentTestCase::query()->sole()->criteria[0]['text']))->toBe('Responder de acuerdo con esto: «Enviamos a Cali y a Palmira.»');

    // Cerrar sin aplicar.
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Otra regla.']));
    $left = ($this->say)('Otra cosa.')->assertCreated()->json('message.id');
    ($this->step)($left, 'dismiss')->assertOk();
    ($this->step)($left, 'apply')->assertStatus(422);
});

it('con varios agentes, la prueba corre con el que atendió ese chat', function () {
    $sales = ($this->in)(function () {
        $agent = AgentProfile::query()->create(['workspace_id' => $this->ws->id, 'key' => 'ventas', 'name' => 'Ventas', 'persona_name' => 'Valentina', 'role' => 'sales', 'status' => 'active', 'position' => 1]);
        app(AgentConfig::class)->publish($this->ws, $this->owner->id);
        $this->turn->forceFill(['ai_agent_id' => $agent->id])->save();

        return $agent;
    });
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Di que enviamos a Cali.']));
    $id = ($this->say)('Sí enviamos a Cali.')->assertCreated()->json('message.id');
    $ai = FakeAiGateway::install()->reply('Hola.')->reply('Sí, a Cali.')->replyJson(correctionVerdict(true));
    ($this->step)($id, 'apply', ['save_test' => true, 'check' => true])->assertOk()->assertJsonPath('correction.check.own.status', 'pass');
    expect(($this->in)(fn () => AgentTestCase::query()->sole()->situation['agent'] ?? null))->toBe($sales->key)
        ->and($ai->requests[0]['request']->system)->toContain('Valentina');
});

it('corrige un mensaje que la IA mandó sin que el cliente escribiera: la prueba llega hasta ahí y no más allá', function () {
    $nudge = ($this->message)('out', '¿Pudiste pensarlo? Hoy tienes 10% de descuento.');
    $turn = ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'reply_message_id' => $nudge->id, 'mode' => 'auto', 'is_test' => false, 'status' => 'replied']));
    ($this->message)('in', 'Esto lo escribió después');
    $url = "{$this->api}/agent/turns/{$turn->publicId()}/correction";

    $ai = FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'No ofrezcas descuentos al retomar un chat.']));
    $id = $this->actingAs($this->owner)->postJson($url, ['text' => 'No ofrezcas descuentos al retomar un chat.'])->assertCreated()->json('message.id');
    expect($ai->requests[0]['request']->messages[0]['content'])->toContain('El cliente no había escrito nada nuevo')->not->toContain('(no se sabe)')->not->toContain('Esto lo escribió después');
    $this->actingAs($this->owner)->postJson("{$url}/{$id}/apply", ['save_test' => true])->assertOk()->assertJsonPath('problems', []);
    expect(($this->in)(fn () => AgentTestCase::query()->sole()->messages))->toBe(['Soy [cliente] [cliente]. ¿Hacen envíos a Cali?', 'Es para el sábado']);
});

it('si el cliente mandó una foto, quien corrige con la IA sabe qué foto era', function () {
    ($this->in)(fn () => $this->inbound->forceFill(['payload' => ['type' => 'image', 'vision' => ['status' => 'done', 'kind' => 'product_photo', 'description' => 'Un tarro de pintura azul']]])->save());
    ($this->in)(fn () => Message::query()->where('direction', 'in')->whereKeyNot($this->inbound->id)->delete());
    $ai = FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Si mandan una foto de un tarro, di la referencia.']));
    ($this->say)('Debiste decirle la referencia.')->assertCreated();
    expect($ai->requests[0]['request']->messages[0]['content'])->toContain('Un tarro de pintura azul')->not->toContain('(no se sabe)');
});

it('los datos del cliente no quedan en la prueba, los del negocio sí, y se van con la persona', function () {
    FakeAiGateway::install()->replyJson(correctionPlan(['destino' => 'regla', 'texto' => 'Da el teléfono de la bodega.']));
    $id = ($this->say)('A Laura debiste darle el 601 555 0101 de la bodega.')->assertCreated()->json('message.id');
    ($this->step)($id, 'apply', ['save_test' => true])->assertOk();
    expect(($this->in)(fn () => AgentTestCase::query()->sole()->criteria[0]['text']))->toBe('Responder de acuerdo con esto: «A [nombre] debiste darle el 601 555 0101 de la bodega.»');

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));
    expect(($this->in)(fn () => [AgentTestCase::query()->count(), AgentTraining::query()->sole()->context, AgentTurn::query()->count()]))->toBe([0, null, 0]);
});
