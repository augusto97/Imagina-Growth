<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Actions\TrainAgent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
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

/*
 * 0.38.0 (inteligencia.md §6.20): «Entrenar» es un chat donde el agente con IA aprende de una persona del equipo. Pregunta
 * lo que le falta (lo de «Te pregunta» y las partes vacías de la ficha), recibe correcciones y propone dónde guardar cada
 * cosa (ficha, pregunta frecuente, regla), con el antes y el después. Nada cambia solo: quien administra la bandeja lo
 * aplica; quien solo atiende lo manda a «Por revisar».
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Tienda de pinturas en Bogotá.', 'shipping' => 'El envío a Bogotá vale $12.000 y llega en 2 días hábiles.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

function trainingFaq($test, string $question, string $answer): KnowledgeSource
{
    return ($test->in)(fn () => KnowledgeSource::query()->create(['workspace_id' => $test->ws->id, 'kind' => 'faq', 'title' => $question, 'question' => $question,
        'body' => $answer, 'status' => KnowledgeSource::STATUS_READY]));
}

function trainingQuestion($test, string $question, string $situation): AgentQuestion
{
    return ($test->in)(fn () => AgentQuestion::query()->create(['workspace_id' => $test->ws->id, 'question' => $question, 'kind' => 'unknown', 'origin' => 'rules', 'question_hash' => sha1($question), 'refs' => [],
        'status' => 'pending', 'asks' => 3, 'target' => 'faq', 'context' => ['situation' => $situation]]));
}

/** El último mensaje del agente en la conversación de entrenamiento. */
function trainingLast($test, string $training): AgentTrainingMessage
{
    return ($test->in)(fn () => AgentTrainingMessage::query()->where('role', 'agent')
        ->where('training_id', AgentTraining::query()->get()->first(fn (AgentTraining $t) => $t->publicId() === $training)?->id)->orderByDesc('id')->firstOrFail());
}

it('«Hazme preguntas»: pregunta lo que espera en «Te pregunta» y lo vacío de la ficha, y sin IA lo ordena con reglas', function () {
    FakeAiGateway::install()->enabled = false;
    $q = trainingQuestion($this, '¿Hacen envíos a Medellín? Me lo preguntaron 3 veces.', '¿Hacen envíos a Medellín?');

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'interview'])->assertCreated();
    $id = $res->json('data.id');
    expect($res->json('data.kind'))->toBe('interview')
        ->and($res->json('data.messages.0.role'))->toBe('agent')
        ->and($res->json('data.messages.0.text'))->toContain('¿Hacen envíos a Medellín?')
        ->and($res->json('data.messages.0.ask'))->toBe('question');

    // Responde: va como pregunta frecuente con la situación, y sigue con la primera parte vacía de la ficha (sin tienda:
    // ni envíos ni cambios; «Quiénes somos» ya está).
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$id}/messages", ['text' => 'Sí, enviamos a Medellín en 3 días.'])->assertCreated();
    $agent = $res->json('data.1');
    expect($res->json('data.0.role'))->toBe('owner')
        ->and($agent['change_status'])->toBe('pending')
        ->and($agent['origin'])->toBe('rules')
        ->and($agent['changes'])->toHaveCount(1)
        ->and($agent['changes'][0]['op'])->toBe('create')
        ->and($agent['changes'][0]['after'])->toContain('Medellín en 3 días')
        ->and($agent['text'])->toContain('pregunta frecuente')
        ->and($agent['ask'])->toBe('profile');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertOk()
        ->assertJsonPath('data.change_status', 'applied');
    $faq = ($this->in)(fn () => KnowledgeSource::query()->where('kind', 'faq')->sole());
    expect($faq->question)->toBe('¿Hacen envíos a Medellín?')
        ->and($faq->body)->toBe('Sí, enviamos a Medellín en 3 días.')
        ->and(($this->in)(fn () => $q->refresh()->status))->toBe('answered')
        ->and($q->saved_as)->toBe('faq');

    // La parte de la ficha que preguntó: lo que responde va ahí.
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$id}/messages", ['text' => 'Pinturas, brochas, rodillos y asesoría de color.'])->assertCreated();
    $agent = $res->json('data.1');
    expect($agent['changes'][0]['type'])->toBe('profile')->and($agent['ask'])->toBe('profile');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertOk();
    expect(AgentSettings::current($this->ws->id)->profileTexts()['offer'] ?? null)->toBe('Pinturas, brochas, rodillos y asesoría de color.');

    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'agent.trained')->count())->toBe(2);
});

it('con IA: entiende la corrección, propone editar y crear, descarta lo inválido y lo que inventa cifras', function () {
    $faq = trainingFaq($this, '¿Cuánto vale el envío a Bogotá?', 'El envío a Bogotá vale $15.000.');
    $ai = FakeAiGateway::install()->replyJson([
        'respuesta' => 'Entendido: el envío a Bogotá vale $12.000 y no prometo entregas el mismo día.',
        'cambios' => [
            // r1 y r2 = la ficha (siempre primero), r3 = la pregunta frecuente.
            ['accion' => 'editar', 'item' => 'r3', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => 'El envío a Bogotá vale $12.000.'],
            ['accion' => 'crear', 'item' => '', 'destino' => 'regla', 'campo_ficha' => '', 'pregunta' => '', 'texto' => 'Nunca prometas entregas el mismo día.'],
            // Una cifra que nadie dijo: se descarta.
            ['accion' => 'crear', 'item' => '', 'destino' => 'faq', 'campo_ficha' => '', 'pregunta' => '¿Cuánto vale el envío a Cali?', 'texto' => 'Vale $99.000.'],
            // Una parte que no existe: se descarta.
            ['accion' => 'borrar', 'item' => 'r99', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => ''],
            // Repetido: una sola vez.
            ['accion' => 'crear', 'item' => '', 'destino' => 'regla', 'campo_ficha' => '', 'pregunta' => '', 'texto' => 'Nunca prometas entregas el mismo día.'],
        ],
        'siguiente_pregunta' => '',
    ]);

    $id = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'free'])->assertCreated()->json('data.id');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$id}/messages",
        ['text' => 'El envío a Bogotá vale $12.000, la pregunta frecuente está mal. Y nunca prometas entregas el mismo día.'])->assertCreated();

    $prompt = $ai->requests[0]['request']->messages[0]['content'];
    expect($prompt)->toContain('[r3] Pregunta frecuente: ¿Cuánto vale el envío a Bogotá?')
        ->and($ai->requests[0]['request']->feature)->toBe(TrainAgent::FEATURE);
    $agent = $res->json('data.1');
    expect($agent['origin'])->toBe('ai')
        ->and($agent['text'])->toContain('$12.000')
        ->and($agent['changes'])->toHaveCount(2)
        ->and($agent['changes'][0]['op'])->toBe('edit')
        ->and($agent['changes'][0]['before'])->toContain('$15.000')
        ->and($agent['changes'][0]['after'])->toContain('$12.000')
        ->and($agent['changes'][1]['op'])->toBe('create');

    // Cambia el texto de la regla antes de aplicarla.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply", ['edits' => [1 => ['text' => 'No prometas entregas el mismo día: di que llegan en 2 días hábiles.']]])
        ->assertOk()->assertJsonPath('data.change_status', 'applied')->assertJsonPath('data.changes.0.before', null);
    expect(($this->in)(fn () => $faq->refresh()->body))->toBe('El envío a Bogotá vale $12.000.');
    $lesson = ($this->in)(fn () => AgentLesson::query()->sole());
    expect($lesson->lesson)->toBe('No prometas entregas el mismo día: di que llegan en 2 días hábiles.')
        ->and($lesson->source)->toBe('training')
        ->and($lesson->status)->toBe('active');
});

it('quien solo atiende la bandeja lo manda a «Por revisar»; al aplicarlo allá, el chat lo dice', function () {
    FakeAiGateway::install()->enabled = false;
    $agentUser = $this->addMember($this->ws, WorkspaceRole::Agent);

    $res = $this->actingAs($agentUser)->getJson("{$this->api}/agent/training")->assertOk();
    expect($res->json('data'))->toBeNull()->and($res->json('can_apply'))->toBeFalse()->and($res->json('ai_available'))->toBeFalse();

    $id = $this->actingAs($agentUser)->postJson("{$this->api}/agent/training", ['kind' => 'free'])->assertCreated()->json('data.id');
    $agent = $this->actingAs($agentUser)->postJson("{$this->api}/agent/training/{$id}/messages", ['text' => 'Cuando pidan factura electrónica, pide el correo para enviarla.'])
        ->assertCreated()->json('data.1');
    $this->actingAs($agentUser)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertOk()->assertJsonPath('data.change_status', 'sent');

    expect(($this->in)(fn () => AgentLesson::query()->count()))->toBe(0);
    $proposal = ($this->in)(fn () => AgentProposal::query()->sole());
    expect($proposal->kind)->toBe('taught')->and($proposal->origin)->toBe('training')->and($proposal->status)->toBe('pending')
        ->and($proposal->title)->toContain('Nueva regla')
        ->and(Notice::query()->where('user_id', $this->owner->id)->where('kind', 'agent.knowledge')->exists())->toBeTrue();
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/proposals")->assertOk()->assertJsonPath('data.0.kind', 'taught');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$proposal->publicId()}/apply", ['option' => 0])->assertOk();
    $lesson = ($this->in)(fn () => AgentLesson::query()->sole());
    expect($lesson->source)->toBe('training')
        ->and(($this->in)(fn () => AgentTrainingMessage::query()->where('change_status', 'applied')->count()))->toBe(1);
    $this->actingAs($agentUser)->getJson("{$this->api}/agent/training")->assertOk()->assertJsonPath('data.messages.2.change_status', 'applied');
});

it('si lo que toca cambió mientras tanto no lo aplica; «Descartar» lo deja así', function () {
    $faq = trainingFaq($this, '¿Cuánto vale el envío a Bogotá?', 'El envío a Bogotá vale $15.000.');
    FakeAiGateway::install()->replyJson(['respuesta' => 'Lo corrijo.', 'cambios' => [
        ['accion' => 'editar', 'item' => 'r3', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => 'El envío a Bogotá vale $12.000.'],
    ], 'siguiente_pregunta' => '']);
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'free'])->assertCreated()->json('data.id');
    $agent = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$id}/messages", ['text' => 'El envío a Bogotá vale $12.000.'])->assertCreated()->json('data.1');

    ($this->in)(fn () => $faq->forceFill(['body' => 'El envío a Bogotá vale $13.000.'])->save());
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertStatus(422)->assertJsonValidationErrors('changes');
    expect(($this->in)(fn () => $faq->refresh()->body))->toBe('El envío a Bogotá vale $13.000.')
        ->and(trainingLast($this, $id)->change_status)->toBe('stale');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/dismiss")->assertOk()->assertJsonPath('data.change_status', 'dismissed');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertStatus(422);
});

it('corregir una respuesta: sin datos del cliente, la marca como equivocada y la regla queda con su ejemplo', function () {
    FakeAiGateway::install()->enabled = false;
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'last_name' => 'Gómez', 'phone' => '+573001112233']));
    $conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id,
        'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $msg = fn (string $direction, string $text) => ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
        'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $conversation->id,
    ]));
    $in = $msg('in', 'Hola, soy Laura. ¿Hacen envíos a Cali? Mi correo es laura@correo.com');
    $out = $msg('out', 'Hola Laura, no hacemos envíos a Cali.');
    $turn = ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $conversation->id,
        'inbound_message_id' => $in->id, 'reply_message_id' => $out->id, 'mode' => 'auto', 'is_test' => false, 'status' => 'replied']));

    // En la bandeja, la respuesta lleva su turno para el enlace «Corregir»; el mensaje del cliente no.
    $rows = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$conversation->publicId()}")->assertOk()->json('messages'))->keyBy('id');
    expect($rows[$out->publicId()]['ai_turn'])->toBe($turn->publicId())->and($rows[$in->publicId()]['ai_turn'])->toBeNull();

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'turn', 'turn' => $turn->publicId()])->assertCreated();
    $context = $res->json('data.context');
    expect($context['customer'])->toContain('¿Hacen envíos a Cali?')->not->toContain('laura@correo.com')->not->toContain('Laura')
        ->and($context['reply'])->toContain('no hacemos envíos a Cali')->not->toContain('Laura')
        ->and($res->json('data.messages.0.ask'))->toBe('turn');

    $id = $res->json('data.id');
    $agent = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$id}/messages", ['text' => 'Sí enviamos a Cali con Servientrega. Nunca digas que no sin revisar la ficha.'])
        ->assertCreated()->json('data.1');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertOk();

    $turn->refresh();
    expect($turn->review_status)->toBe('wrong')->and($turn->flagged)->toBeTrue()
        ->and($turn->validation['taught_training'] ?? null)->toBe($agent['id']);
    $lesson = ($this->in)(fn () => AgentLesson::query()->sole());
    expect($lesson->turn_id)->toBe($turn->id)->and($lesson->conversation_id)->toBe($conversation->id)
        ->and($lesson->example['customer'] ?? '')->not->toContain('laura@correo.com');

    // Borrar los datos de la persona se lleva lo que se corrigió de su chat.
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $contact));
    $training = ($this->in)(fn () => AgentTraining::query()->sole());
    expect($training->conversation_id)->toBeNull()->and($training->context)->toBeNull();
});

it('corregir una respuesta de «Pruébalo», que no tiene chat, no dice que el agente escribió primero (0.87.0)', function () {
    $turn = ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'mode' => 'auto', 'is_test' => true, 'status' => 'replied', 'suggestion' => 'No hacemos envíos a Cali.']));
    $ai = FakeAiGateway::install()->replyJson(['respuesta' => 'Listo.', 'cambios' => [], 'siguiente_pregunta' => '']);
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'turn', 'turn' => $turn->publicId()])->assertCreated()->json('data.id');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$id}/messages", ['text' => 'Sí enviamos a Cali.'])->assertCreated();
    expect($ai->requests[0]['request']->messages[0]['content'])->toContain('Tú respondiste: «No hacemos envíos a Cali.»')->not->toContain('no había escrito nada nuevo');
});

it('una pregunta de «Te pregunta» se responde en el chat y queda respondida', function () {
    FakeAiGateway::install()->enabled = false;
    $q = trainingQuestion($this, '¿Venden impermeabilizante para techos?', '¿Venden impermeabilizante?');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'question', 'question' => $q->publicId()])->assertCreated();
    expect($res->json('data.messages.0.text'))->toBe('¿Venden impermeabilizante para techos?');
    $agent = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$res->json('data.id')}/messages", ['text' => 'Sí, el Sika Techo en galón y cuñete.'])
        ->assertCreated()->json('data.1');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertOk();
    expect(($this->in)(fn () => $q->refresh()->status))->toBe('answered')
        ->and(($this->in)(fn () => KnowledgeSource::query()->where('kind', 'faq')->sole()->question))->toBe('¿Venden impermeabilizante?');

    // Ya no está pendiente: no se puede empezar otra vez con ella.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'question', 'question' => $q->publicId()])->assertStatus(422);
});

it('una conversación nueva cierra la anterior y la IA tiene un tope diario', function () {
    config(['igr-ai.learning.trainer_daily_calls' => 1]);
    $ai = FakeAiGateway::install()->replyJson(['respuesta' => 'Listo.', 'cambios' => [], 'siguiente_pregunta' => '']);
    $first = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'free'])->assertCreated()->json('data.id');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$first}/messages", ['text' => 'Hola'])->assertCreated()
        ->assertJsonPath('data.1.origin', 'ai')->assertJsonPath('data.1.change_status', null);

    $second = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'free'])->assertCreated()->json('data.id');
    expect(($this->in)(fn () => AgentTraining::query()->where('status', 'open')->count()))->toBe(1);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$first}/messages", ['text' => 'Otra cosa'])->assertStatus(422);

    // Pasó el tope: no llama a la IA y lo ordena con reglas.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$second}/messages", ['text' => 'Saluda siempre con el nombre de la tienda.'])->assertCreated()
        ->assertJsonPath('data.1.origin', 'rules');
    expect($ai->requests)->toHaveCount(1);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/training")->assertOk()->assertJsonPath('data.id', $second)->assertJsonPath('can_apply', true);
});

it('las conversaciones de «Entrenar» sin actividad en 180 días se borran; lo aplicado queda', function () {
    FakeAiGateway::install()->enabled = false;
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training", ['kind' => 'free'])->assertCreated()->json('data.id');
    $agent = $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/{$id}/messages", ['text' => 'Despide siempre con «¡Gracias por elegirnos!».'])
        ->assertCreated()->json('data.1');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/training/messages/{$agent['id']}/apply")->assertOk();

    $this->travel(181)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('ai_agent_trainings')->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(DB::table('ai_agent_training_messages')->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(($this->in)(fn () => AgentLesson::query()->count()))->toBe(1);
});
