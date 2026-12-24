<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Actions\GenerateAgentQuestions;
use App\Domain\Intelligence\Ai\Agent\Jobs\AskOwner;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeGap;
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

/*
 * Lote 0.13.0 (inteligencia.md §6.10): el agente le pregunta al dueño lo que no sabe. Revisa sus conversaciones (preguntas
 * sin responder, chats que pasó, errores marcados), arma hasta 3 preguntas sin datos de clientes, con una respuesta sugerida
 * si el equipo ya respondió algo, y avisa. Lo que responde el dueño queda en lo que sabe el agente (pregunta frecuente,
 * regla, ficha o «que lo atienda mi equipo»); nada se aprende sin su respuesta.
 */

beforeEach(function () {
    // Miércoles a las 10:00 en Bogotá: horario de oficina.
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Tienda de pinturas en Bogotá.', 'offer' => 'Pinturas, brochas y rodillos.', 'hours' => 'Lunes a sábado de 8 a 6.',
            'payment_methods' => 'Nequi, PSE y efectivo.', 'contact' => 'Calle 14 # 20-30, Bogotá.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

function questionsMessage($test, string $direction, string $text, string $source = 'inbox', ?string $key = null): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $direction, 'kind' => 'service', 'source_type' => $source, 'idempotency_key' => $key,
        'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $test->conversation->id,
    ]));
}

/** El cliente escribe, la IA pasa el chat porque no sabía y alguien del equipo responde. */
function questionsHandoff($test, string $customer, string $team): AgentTurn
{
    $inbound = questionsMessage($test, 'in', $customer);
    $turn = ($test->in)(fn () => AgentTurn::query()->create(['workspace_id' => $test->ws->id, 'conversation_id' => $test->conversation->id,
        'inbound_message_id' => $inbound->id, 'mode' => 'auto', 'is_test' => false, 'status' => 'handoff', 'handoff_reason' => 'needs_person']));
    questionsMessage($test, 'out', $team);

    return $turn;
}

function questionsGap($test, string $question, int $times = 1): KnowledgeGap
{
    $gap = null;
    for ($i = 0; $i < $times; $i++) {
        $gap = ($test->in)(fn () => app(RecordKnowledgeGap::class)->handle($test->ws->id, $question));
    }

    return $gap;
}

function questionsRun($test): array
{
    return ($test->in)(fn () => app(GenerateAgentQuestions::class)->handle($test->ws));
}

it('revisa sus chats, le pregunta al dueño lo que no sabe y le avisa', function () {
    $gap = questionsGap($this, '¿Hacen envíos a Medellín? mi número es 3001112233', 3);
    $turn = questionsHandoff($this, '¿Pintan casas? Escríbeme al 3001112233', 'Sí, hacemos pintura de interiores. La visita para cotizar cuesta 50.000.');
    $ai = FakeAiGateway::install()->replyJson(['preguntas' => [
        ['pregunta' => 'Varios clientes preguntan si hacen envíos a Medellín. ¿Los hacen?', 'por_que' => 'Me lo preguntaron 3 veces esta semana.',
            'tipo' => 'desconocido', 'guardar_en' => 'faq', 'campo_ficha' => '', 'situacion' => '¿Hacen envíos a Medellín?', 'respuesta_sugerida' => '', 'senales' => ['s1']],
        ['pregunta' => '¿Ofrecen el servicio de pintar casas? Tuve que pasar un chat porque no sabía.', 'por_que' => 'Pasé un chat por esto.',
            'tipo' => 'confirmar', 'guardar_en' => 'faq', 'campo_ficha' => '', 'situacion' => '¿Pintan casas?',
            'respuesta_sugerida' => 'Sí, pintamos interiores. La visita para cotizar cuesta 50.000.', 'senales' => ['s2']],
        // Una cifra que no está en lo que vio: la pregunta no va.
        ['pregunta' => '¿Es cierto que el galón cuesta 89.000?', 'por_que' => 'No sé.', 'tipo' => 'confirmar', 'guardar_en' => 'faq', 'campo_ficha' => '',
            'situacion' => '', 'respuesta_sugerida' => '', 'senales' => []],
    ]]);

    $created = questionsRun($this);

    expect($created)->toHaveCount(2);
    $request = end($ai->requests)['request'];
    $prompt = json_encode($request->messages, JSON_UNESCAPED_UNICODE);
    // Lo que ve la IA: sin teléfonos de clientes; con lo que ya sabe (para no preguntarlo) y lo que respondió el equipo.
    expect($request->feature)->toBe('agent_questions')
        ->and($prompt)->not->toContain('3001112233')
        ->and($prompt)->toContain('Pinturas, brochas y rodillos.')
        ->and($prompt)->toContain('[s1] Pregunta que no supo responder (3 veces)')
        ->and($prompt)->toContain('Respondió el equipo: Sí, hacemos pintura de interiores.');

    [$shipping, $houses] = ($this->in)(fn () => AgentQuestion::query()->orderBy('id')->get()->all());
    expect($shipping->status)->toBe('pending')->and($shipping->kind)->toBe('unknown')->and($shipping->target)->toBe('faq')
        ->and($shipping->asks)->toBe(3)->and($shipping->origin)->toBe('ai')->and($shipping->refs['gaps'])->toBe([$gap->id])
        ->and($shipping->context['situation'])->toBe('¿Hacen envíos a Medellín?')
        ->and($shipping->proposed_answer)->toBeNull();
    // La respuesta sugerida sale de lo que respondió el equipo, con sus cifras.
    expect($houses->kind)->toBe('confirm')->and($houses->proposed_answer)->toBe('Sí, pintamos interiores. La visita para cotizar cuesta 50.000.')
        ->and($houses->refs['turns'])->toBe([$turn->id])->and($houses->context['team'])->toContain('50.000');
    // Las preguntas no guardan teléfonos y se cifran en reposo.
    expect(json_encode($houses->context))->not->toContain('3001112233');
    $raw = DB::table('ai_agent_questions')->where('id', $houses->id)->value('question');
    expect($raw)->not->toContain('pintar casas');

    // Aviso a quien administra la bandeja.
    $notice = ($this->in)(fn () => Notice::query()->where('user_id', $this->owner->id)->where('kind', 'agent.questions')->sole());
    expect($notice->title)->toBe('Tu agente con IA tiene 2 preguntas para ti')->and($notice->url)->toContain('bandeja/agente?seccion=revisar&parte=preguntas');

    // Lo que ya usó no vuelve: al día siguiente, sin nada nuevo, no pregunta lo mismo.
    $this->travel(1)->days();
    $ai->replyJson(['preguntas' => [['pregunta' => 'Varios clientes preguntan si hacen envíos a Medellín. ¿Los hacen?', 'por_que' => '', 'tipo' => 'desconocido',
        'guardar_en' => 'faq', 'campo_ficha' => '', 'situacion' => '', 'respuesta_sugerida' => '', 'senales' => []]]]);
    expect(questionsRun($this))->toBe([]);
});

it('la respuesta sugerida con cifras que el equipo no dio no se muestra', function () {
    questionsHandoff($this, '¿Cuánto vale pintar una habitación?', 'Depende del tamaño, te mandamos a alguien a cotizar.');
    FakeAiGateway::install()->replyJson(['preguntas' => [
        ['pregunta' => '¿Cuánto cobran por pintar una habitación?', 'por_que' => 'Me lo preguntaron.', 'tipo' => 'desconocido', 'guardar_en' => 'faq',
            'campo_ficha' => '', 'situacion' => '¿Cuánto vale pintar una habitación?', 'respuesta_sugerida' => 'Pintar una habitación cuesta 350.000.', 'senales' => ['s1']],
    ]]);

    questionsRun($this);

    $q = ($this->in)(fn () => AgentQuestion::query()->sole());
    expect($q->proposed_answer)->toBeNull();
});

it('sin IA pregunta igual: lo que más le preguntan y lo que falta en la ficha', function () {
    ($this->in)(fn () => AgentSettings::query()->update(['profile' => json_encode(['about' => 'Tienda de pinturas en Bogotá.'])]));
    questionsGap($this, '¿Venden impermeabilizante?', 4);
    questionsGap($this, '¿Tienen pintura epóxica?');
    $ai = FakeAiGateway::install();
    $ai->enabled = false;

    $created = questionsRun($this);

    expect(collect($created)->pluck('question')->all())->toBe([
        'Un cliente preguntó «¿Venden impermeabilizante?». ¿Qué le respondo?',
        'Un cliente preguntó «¿Tienen pintura epóxica?». ¿Qué le respondo?',
        '¿Qué productos o servicios ofreces y cuáles son los principales?',
    ])->and($created[0]->origin)->toBe('rules')->and($created[0]->asks)->toBe(4)
        ->and($created[0]->context['why'])->toBe('Me lo han preguntado 4 veces y no encontré la respuesta en lo que sé.')
        ->and($created[2]->target)->toBe('profile:offer');
});

it('no insiste: con 8 preguntas esperando no hace más, y con «Te pregunta» apagado no pregunta', function () {
    questionsGap($this, '¿Venden impermeabilizante?', 2);
    FakeAiGateway::install()->enabled = false;
    ($this->in)(function () {
        foreach (range(1, GenerateAgentQuestions::MAX_PENDING) as $i) {
            AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => "Pregunta {$i}", 'kind' => 'unknown', 'target' => 'faq',
                'status' => 'pending', 'origin' => 'rules', 'question_hash' => sha1("p{$i}"), 'refs' => []]);
        }
    });
    expect(questionsRun($this))->toBe([]);

    ($this->in)(fn () => AgentQuestion::query()->update(['status' => 'dismissed']));
    $settings = $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings")->assertOk()->json('settings');
    $payload = array_replace(array_diff_key($settings, array_flip(['scope', 'policies', 'updated_at'])), ['learning' => ['ask' => false]]);
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $payload)->assertOk()->assertJsonPath('settings.learning', ['mode' => 'auto', 'memory' => true, 'ask' => false, 'organize' => true]);
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id)->learningRules()['ask']))->toBeFalse();
    expect(questionsRun($this))->toBe([]);
});

it('lo que dejó por aprobar un oficio no la calla: el tope es de lo que ella pregunta', function () {
    questionsGap($this, '¿Venden impermeabilizante?', 2);
    FakeAiGateway::install()->enabled = false;
    ($this->in)(function () {
        foreach (range(1, GenerateAgentQuestions::MAX_PENDING) as $i) {
            AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => "Respuesta por aprobar número {$i}", 'kind' => 'confirm', 'target' => 'faq',
                'status' => 'pending', 'origin' => 'setup', 'proposed_answer' => 'Sí.', 'question_hash' => sha1("k{$i}"), 'refs' => []]);
        }
    });
    expect(collect(questionsRun($this))->pluck('question')->first())->toContain('¿Venden impermeabilizante?');
});

it('responder como pregunta frecuente la deja en «Lo que sabe» y cierra las preguntas sin responder', function () {
    $gap = questionsGap($this, '¿Hacen envíos a Medellín?', 2);
    FakeAiGateway::install()->enabled = false;
    [$q] = questionsRun($this);

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/questions")->assertOk();
    expect($res->json('counts.pending'))->toBe(1)->and($res->json('data.0.id'))->toBe($q->publicId())
        ->and($res->json('data.0.situation'))->toBe('¿Hacen envíos a Medellín?')->and($res->json('data.0.asks'))->toBe(2);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", [
        'answer' => 'Sí, enviamos a todo el país con Servientrega. Llega en 2 a 4 días hábiles.', 'save_as' => 'faq',
    ])->assertOk();
    expect($res->json('data.status'))->toBe('answered')->and($res->json('data.saved_as'))->toBe('faq')->and($res->json('data.result_id'))->toStartWith('kns_');

    $source = ($this->in)(fn () => KnowledgeSource::query()->sole());
    expect($source->kind)->toBe('faq')->and($source->question)->toBe('¿Hacen envíos a Medellín?')->and($source->body)->toContain('Servientrega');
    expect($gap->fresh()->status)->toBe('answered')->and($gap->fresh()->source_id)->toBe($source->id);
    expect(DB::table('audit_logs')->where('action', 'agent.question_answered')->exists())->toBeTrue();

    // Ya respondida, no se responde dos veces.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => 'Otra', 'save_as' => 'faq'])->assertStatus(422);
});

it('responder como regla, en la ficha o «que lo atienda mi equipo»', function () {
    FakeAiGateway::install()->enabled = false;
    $make = fn (string $text, string $target) => ($this->in)(fn () => AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => $text,
        'context' => ['situation' => $text], 'kind' => 'behavior', 'target' => $target, 'status' => 'pending', 'origin' => 'ai', 'question_hash' => sha1($text), 'refs' => []]));

    $rule = $make('¿Qué hago si piden factura electrónica?', 'lesson');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$rule->publicId()}/answer", [
        'answer' => str_repeat('Larga ', 60), 'save_as' => 'lesson',
    ])->assertStatus(422)->assertJsonValidationErrors('answer');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$rule->publicId()}/answer", [
        'answer' => 'Si piden factura electrónica, pide su correo y dile que llega el mismo día.', 'save_as' => 'lesson',
    ])->assertOk();
    $lesson = ($this->in)(fn () => AgentLesson::query()->sole());
    expect($lesson->status)->toBe('active')->and($lesson->source)->toBe('question')->and($lesson->lesson)->toContain('factura electrónica');

    $profile = $make('¿Cuál es tu política de cambios?', 'profile:returns');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$profile->publicId()}/answer", [
        'answer' => 'Cambios dentro de los 30 días con la factura.', 'save_as' => 'profile',
    ])->assertOk()->assertJsonPath('data.result_id', 'profile:returns');
    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect($settings->profile['returns'])->toBe('Cambios dentro de los 30 días con la factura.')
        ->and($settings->profile['about'])->toBe('Tienda de pinturas en Bogotá.');

    $handoff = $make('¿Hacen descuentos por volumen?', 'faq');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$handoff->publicId()}/answer", ['answer' => '', 'save_as' => 'handoff'])->assertOk();
    $rule = ($this->in)(fn () => AgentLesson::query()->where('lesson', 'like', '%descuentos%')->sole());
    expect($rule->lesson)->toBe('Si preguntan «Hacen descuentos por volumen», no lo respondas tú: pasa el chat a una persona del equipo.')
        ->and($rule->status)->toBe('active');
});

it('descartar una pregunta descarta lo que la originó y no vuelve', function () {
    $gap = questionsGap($this, '¿Venden comida para perros?', 2);
    FakeAiGateway::install()->enabled = false;
    [$q] = questionsRun($this);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/dismiss")->assertOk()->assertJsonPath('data.status', 'dismissed');
    expect($gap->fresh()->status)->toBe('dismissed');

    $this->travel(1)->days();
    questionsGap($this, '¿Venden comida para perros?');
    expect(collect(questionsRun($this))->pluck('question')->all())->not->toContain($q->question);
});

it('solo quien administra la bandeja ve y responde las preguntas; cada negocio, las suyas', function () {
    FakeAiGateway::install()->enabled = false;
    questionsGap($this, '¿Venden impermeabilizante?');
    [$q] = questionsRun($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->api}/agent/questions")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => 'Sí', 'save_as' => 'faq'])->assertForbidden();

    $other = $this->userWith2fa();
    $ws2 = $this->workspaceFor($other, 'Otra tienda');
    $this->actingAs($other)->postJson("/api/w/{$ws2->publicId()}/agent/questions/{$q->publicId()}/dismiss")->assertNotFound();
    $this->actingAs($other)->getJson("/api/w/{$ws2->publicId()}/agent/questions")->assertOk()->assertJsonPath('counts.pending', 0);
});

it('revisa una vez al día en horario de oficina; «Revisar ahora» no espera', function () {
    Queue::fake();
    $this->artisan('igr:agent:questions')->assertSuccessful();
    Queue::assertPushed(AskOwner::class, fn (AskOwner $job) => $job->workspaceId() === $this->ws->id);

    // Ya revisó hoy: no repite.
    Cache::forever(GenerateAgentQuestions::lastRunKey($this->ws->id), now()->getTimestamp());
    expect(($this->in)(fn () => GenerateAgentQuestions::due($this->ws)))->toBeFalse();
    // De noche en Bogotá, tampoco.
    Cache::forget(GenerateAgentQuestions::lastRunKey($this->ws->id));
    $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'UTC'));
    expect(($this->in)(fn () => GenerateAgentQuestions::due($this->ws)))->toBeFalse();

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/review")->assertStatus(202);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/review")->assertStatus(429);
    Queue::assertPushed(AskOwner::class, 2);
});

it('el resumen del agente cuenta las preguntas que esperan respuesta', function () {
    FakeAiGateway::install()->enabled = false;
    questionsGap($this, '¿Venden impermeabilizante?');
    questionsRun($this);

    $this->actingAs($this->owner)->getJson("{$this->api}/agent/performance")->assertOk()->assertJsonPath('learning.questions', 1);
});

it('al borrar los datos de un cliente y con el tiempo, las preguntas pierden lo que escribieron los clientes', function () {
    questionsHandoff($this, '¿Pintan casas?', 'Hola Laura, sí: la visita para cotizar cuesta 50.000.');
    FakeAiGateway::install()->replyJson(['preguntas' => [
        ['pregunta' => '¿Ofrecen pintar casas?', 'por_que' => 'Pasé un chat por esto.', 'tipo' => 'confirmar', 'guardar_en' => 'faq', 'campo_ficha' => '',
            'situacion' => '¿Pintan casas?', 'respuesta_sugerida' => 'Sí, la visita para cotizar cuesta 50.000.', 'senales' => ['s1']],
    ]]);
    questionsRun($this);
    $q = ($this->in)(fn () => AgentQuestion::query()->sole());
    expect($q->context['examples'])->toBe(['¿Pintan casas?'])->and($q->proposed_answer)->not->toBeNull();

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));

    $q = ($this->in)(fn () => $q->fresh());
    expect($counts['ai_agent_questions'])->toBe(1)
        ->and($q->context)->toBe(['why' => 'Pasé un chat por esto.', 'situation' => '¿Pintan casas?'])
        ->and($q->proposed_answer)->toBeNull()->and($q->refs['turns'])->toBe([])
        ->and($q->question)->toBe('¿Ofrecen pintar casas?');

    // A los 180 días, el contexto se vacía (la pregunta y la respuesta del dueño quedan).
    $this->travel(181)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(($this->in)(fn () => $q->fresh()->context))->toBeNull();
});
