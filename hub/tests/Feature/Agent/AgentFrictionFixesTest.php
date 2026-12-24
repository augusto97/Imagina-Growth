<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agent\Support\FrictionFixtures;
use Tests\Feature\Home\Support\BriefFixtures;

uses(FrictionFixtures::class, BriefFixtures::class);

/*
 * Lo que se hace con cada freno (0.89.0, docs/diseno/se-mantiene-solo.md §6): comprobar la respuesta con lo que preguntaron esos chats sin
 * escribirle a nadie, y los dos frenos que no son de saber: no había espacio en la agenda y una acción del negocio que falla.
 */
beforeEach(fn () => $this->setUpFrictions());

/** Un freno contestado: tres chats distintos por la entrega y la respuesta guardada como pregunta frecuente. */
function frictionAnswered($test, string $answer = 'De 3 a 5 días hábiles.'): AgentQuestion
{
    foreach (['Laura' => '¿Cuánto se demora el envío?', 'Pedro' => '¿En cuántos días entregan?', 'Sofía' => '¿Cuándo llega?'] as $name => $asks) {
        $test->passed($test->chatOf($name), $asks, query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->replyJson(['asuntos' => [$test->theme('tus tiempos de entrega', ['s1', 's2', 's3'], '¿En cuánto entregan?', '¿Cuánto se demora el envío?')], 'ajenas' => []]);
    $test->group();
    $q = $test->questions()[0];
    if ($answer !== '') {
        $test->actingAs($test->owner)->postJson("{$test->api}/agent/questions/{$q->publicId()}/answer", ['answer' => $answer, 'save_as' => 'faq'])->assertOk();
    }

    return $q;
}

/** @return array<string, mixed> el veredicto del juez */
function frictionVerdict(bool $ok, string $why = ''): array
{
    return ['veredictos' => [['indice' => 1, 'cumple' => $ok, 'motivo' => $why]]];
}

it('pidieron cita y no había espacio: cuenta personas y lleva a los horarios de ese servicio', function () {
    $cut = $this->service('Corte de cabello');
    ($this->in)(fn () => $cut->forceFill(['price' => 50000])->save());
    $ana = $this->chatOf('Ana');
    $this->noSlots($ana, $cut, date: '2026-12-05');
    $this->noSlots($ana, $cut, '¿Y el domingo?', '2026-12-06');
    $this->noSlots($this->chatOf(contact: ($this->in)(fn () => Contact::query()->findOrFail($ana->contact_id))), $cut); // la misma persona, por otro chat
    foreach (['Luis', 'Eva'] as $name) {
        $this->noSlots($this->chatOf($name), $cut);
    }
    // No es falta de espacio: ya agendó las veces que se puede, o se le vence el paquete.
    $this->turnIn($this->chatOf('Tope'), '¿Otra cita?', [], [['offer_appointment_slots', ['service_id' => $cut->publicId()], ['available' => false, 'reason' => 'limit', 'service' => $cut->name]]]);
    // Un proveedor tampoco cuenta.
    $this->noSlots($this->chatOf('Proveedor', 'supplier'), $cut);
    $ai = FakeAiGateway::install();
    $this->group();

    $list = $this->frictions();
    expect($list['data'])->toHaveCount(1)
        ->and($list['data'][0])->toMatchArray(['id' => $cut->publicId(), 'kind' => 'slots', 'name' => 'Corte de cabello', 'count' => 3, 'question' => null, 'to' => 'agenda?pestana=personas&servicio='.$cut->publicId()])
        // Lo dice la herramienta de horarios: no hace falta la IA ni se vuelve una pregunta.
        ->and($ai->requests)->toBe([])->and($this->questions())->toBe([]);
    $chats = $this->actingAs($this->owner)->getJson("{$this->api}/agent/frictions/{$cut->publicId()}/chats")->assertOk()->json();
    expect($chats['total'])->toBe(3)->and($chats['data'])->toHaveCount(3)->and(array_unique(array_column($chats['data'], 'how')))->toBe(['slots'])
        ->and(collect($chats['data'])->pluck('name')->all())->toEqualCanonicalizing(['Ana', 'Luis', 'Eva']);

    $point = $this->brief($this->ws, $this->owner)->find('agent_slots:'.$cut->publicId());
    expect($point?->title)->toBe('3 personas pidieron cita para «Corte de cabello» y no había espacio')->and($point?->why)->toContain('Cada cita vale $50.000')
        ->and($point?->fix)->toMatchArray(['kind' => 'link', 'to' => 'agenda?pestana=personas&servicio='.$cut->publicId()])->and($point?->money)->toBeNull();

    // Quien no administra lo ve, sin el enlace a los horarios.
    expect($this->frictions($this->addMember($this->ws, WorkspaceRole::Agent))['data'][0])->toMatchArray(['count' => 3, 'to' => null]);
});

it('quien después encontró una hora o agendó deja de contar', function () {
    $cut = $this->service();
    [$ana, $luis] = [$this->chatOf('Ana'), $this->chatOf('Luis')];
    foreach ([$ana, $luis, $this->chatOf('Eva'), $this->chatOf('Iván')] as $chat) {
        $this->noSlots($chat, $cut);
    }
    $this->group();
    expect($this->frictions()['data'][0]['count'])->toBe(4);

    $this->travel(1)->hours();
    $this->noSlots($ana, $cut, '¿Y el lunes?', '2026-12-07', available: true);
    ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $luis->contact_id, 'service_id' => $cut->id, 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addMinutes(30),
        'status' => 'booked', 'channel' => 'manual']));
    $this->nextNight();
    expect($this->frictions()['data'])->toBe([]); // quedan dos
});

it('la acción que falla sale en «Cómo va» con los chats que la necesitaron, y en «Para hoy» una sola vez', function () {
    $action = ($this->in)(fn () => AgentAction::query()->create(['workspace_id' => $this->ws->id, 'key' => 'garantia', 'name' => 'Consultar la garantía', 'kind' => 'read', 'when' => 'Cuando pregunte por su garantía.',
        'fields' => [['key' => 'serial', 'label' => 'Serial', 'type' => 'string', 'required' => true, 'from_customer' => true]], 'request' => ['method' => 'GET', 'url' => 'https://erp.test/garantias/{{serial}}', 'headers' => []],
        'auth_type' => 'none', 'response_fields' => [['path' => 'estado', 'label' => 'estado']], 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]));
    ($this->in)(fn () => $action->forceFill(['fail_streak' => 3, 'down_since' => now()->subHours(2), 'down_until' => now()->addMinutes(5)])->save());
    foreach (['Ana', 'Ana', 'Luis'] as $i => $name) {
        $chat = $i === 1 ? $chat : $this->chatOf($name);
        ($this->in)(fn () => AgentActionRun::query()->create(['workspace_id' => $this->ws->id, 'action_id' => $action->id, 'action_key' => 'garantia', 'action_name' => $action->name, 'kind' => 'read', 'conversation_id' => $chat->id,
            'contact_id' => $chat->contact_id, 'status' => 'failed', 'is_test' => false]));
        $this->turnIn($chat, '¿Tengo garantía?', ['status' => 'handoff', 'handoff_reason' => 'needs_person'], [['action_garantia', ['serial' => '1'], ['ok' => false, 'error' => 'timeout']]]);
    }
    $this->group();

    $list = $this->frictions();
    expect($list['data'])->toHaveCount(1)->and($list['data'][0])->toMatchArray(['id' => $action->publicId(), 'kind' => 'action', 'name' => 'Consultar la garantía', 'count' => 2, 'to' => 'bandeja/agente?seccion=atiende&parte=acciones'])
        ->and($this->questions())->toBe([]);
    $agent = array_values(array_filter($this->keys($this->brief($this->ws, $this->owner)->all()), fn (string $key) => str_starts_with($key, 'agent')));
    expect($agent)->toBe(['agent_actions']);
});

it('prueba la respuesta con lo que preguntaron esos chats: no le escribe a nadie ni toca nada', function () {
    $q = frictionAnswered($this);
    $url = "{$this->api}/agent/frictions/{$q->publicId()}/check";
    $before = $this->actingAs($this->owner)->getJson($url)->assertOk()->json();
    expect($before['check'])->toBeNull()->and($before['chats'])->toBe(3)->and($before['question'])->toMatchArray(['id' => $q->publicId(), 'answer' => 'De 3 a 5 días hábiles.', 'saved_as' => 'faq']);
    $count = fn () => ($this->in)(fn () => [Message::query()->count(), AgentTurn::query()->where('is_test', false)->count(), TeamQuestion::query()->count(), AgentQuestion::query()->count(), DB::table('payment_links')->count(), DB::table('leads')->count(),
        Conversation::query()->orderBy('id')->get()->map(fn (Conversation $c) => [$c->status, $c->ai_mode, $c->labels, $c->assignee_id, (string) $c->updated_at])->all()]);
    $had = $count();

    $ai = FakeAiGateway::install()
        ->callTool('search_knowledge', ['query' => 'demora del envío'])->reply('Se demora de 3 a 5 días hábiles.')->replyJson(frictionVerdict(true, 'Dijo de 3 a 5 días hábiles.'))
        ->callTool('handoff_to_human', ['reason' => 'needs_person', 'summary' => 'Pregunta por la entrega.'])->reply('Te paso con una persona.')->replyJson(frictionVerdict(false, 'Pasó el chat.'))
        ->reply('Mañana mismo.')->replyJson(frictionVerdict(false, 'Dijo otra cosa.'));
    $check = $this->actingAs($this->owner)->postJson($url)->assertStatus(202)->json('check');
    expect($check)->toMatchArray(['status' => 'done', 'total' => 3, 'ok' => 1])->and(array_column($check['items'], 'result'))->toBe(['ok', 'passed', 'off'])
        ->and($check['items'][0])->toMatchArray(['said' => 'Se demora de 3 a 5 días hábiles.', 'why' => null])->and($check['items'][2]['why'])->toBe('Dijo otra cosa.')
        ->and(array_column($check['items'], 'asked'))->toEqualCanonicalizing(['¿Cuánto se demora el envío?', '¿En cuántos días entregan?', '¿Cuándo llega?']);

    // Con lo que preguntaron de verdad, sin el nombre de nadie, y sin cambiar nada de esos chats.
    $prompt = (string) json_encode(array_map(fn (array $r) => $r['request']->messages, $ai->requests), JSON_UNESCAPED_UNICODE);
    expect($prompt)->not->toContain('Laura')->not->toContain('Pedro')->and($count())->toBe($had);
    // Al volver a abrirla se ve cómo salió, sin gastar otra vez; y no se mezcla con las pruebas del negocio.
    expect($this->actingAs($this->owner)->getJson($url)->json('check'))->toBe($check)->and($ai->pending())->toBe(0);
    $tests = $this->actingAs($this->owner)->getJson("{$this->api}/agent/tests")->assertOk()->json();
    expect($tests['cases'])->toBe([])->and($tests['last_run'])->toBeNull()->and($this->actingAs($this->owner)->getJson("{$this->api}/agent/tests/runs")->json('runs'))->toBe([]);

    // Si la persona pide borrar sus datos, se va también lo que se probó con su chat.
    $laura = ($this->in)(fn () => Contact::query()->get()->firstOrFail(fn (Contact $c) => $c->first_name === 'Laura'));
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $laura));
    $after = $this->actingAs($this->owner)->getJson($url)->json('check');
    expect($after['items'])->toHaveCount(2)->and(json_encode($after, JSON_UNESCAPED_UNICODE))->not->toContain('¿Cuánto se demora el envío?')
        ->and(($this->in)(fn () => AgentTestCase::query()->count()))->toBe(2);

    // Y con el tiempo se purga con lo demás.
    $this->travel(182)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(($this->in)(fn () => AgentTestCase::query()->count()))->toBe(0)->and($this->actingAs($this->owner)->getJson($url)->json('check'))->toBeNull();
});

it('no prueba lo que no se ha contestado ni gasta dos veces por tocar dos veces', function () {
    $q = frictionAnswered($this, '');
    $url = "{$this->api}/agent/frictions/{$q->publicId()}/check";
    $ai = FakeAiGateway::install();
    $this->actingAs($this->owner)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors(['check' => 'Contesta primero la pregunta']);
    expect($this->actingAs($this->owner)->getJson($url)->json())->toMatchArray(['chats' => 3, 'check' => null])->and($this->actingAs($this->owner)->getJson($url)->json('question'))->toMatchArray(['status' => 'pending', 'chats' => 3]);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => 'De 3 a 5 días hábiles.', 'save_as' => 'faq'])->assertOk();
    Queue::fake();
    $first = $this->actingAs($this->owner)->postJson($url)->assertStatus(202)->json('check');
    $second = $this->actingAs($this->owner)->postJson($url)->assertStatus(202)->json('check');
    expect($first)->toMatchArray(['status' => 'running', 'total' => 3, 'items' => []])->and($second)->toBe($first)->and(($this->in)(fn () => AgentTestCase::query()->count()))->toBe(3)->and($ai->requests)->toBe([]);

    // Sin IA lo dice, y no deja pruebas a medias.
    $other = ($this->in)(fn () => AgentQuestion::query()->findOrFail($q->id)->forceFill(['check_run_id' => null])->save());
    $ai->enabled = false;
    $this->actingAs($this->owner)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors(['target' => 'La IA no está disponible']);
    expect($other)->toBeTrue()->and(($this->in)(fn () => AgentTestCase::query()->count()))->toBe(3);
});

it('al corregirla donde quedó, la hoja y la prueba usan la de ahora, y si seguía pasando se mide desde ahí', function (string $saveAs) {
    $q = frictionAnswered($this, '');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => 'De 3 a 5 días hábiles.', 'save_as' => $saveAs])->assertOk();
    $url = "{$this->api}/agent/frictions/{$q->publicId()}/check";
    Queue::fake();
    $this->actingAs($this->owner)->postJson($url)->assertStatus(202);
    $kept = $this->actingAs($this->owner)->getJson($url)->json('question.result_id');
    $save = fn (array $input) => $saveAs === 'faq'
        ? $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/sources/{$kept}", $input)->assertOk()
        : $this->actingAs($this->owner)->patchJson("{$this->api}/agent/lessons/{$kept}", array_key_exists('body', $input) ? ['lesson' => $input['body']] : ['status' => 'active'])->assertOk();

    // Tocar otra cosa de ella no cambia nada.
    $save(['question' => '¿Cuánto se demora la entrega?']);
    $answered = ($this->in)(fn () => $q->fresh()->answered_at);
    expect($this->actingAs($this->owner)->getJson($url)->json())->toMatchArray(['gone' => false])->and($this->actingAs($this->owner)->getJson($url)->json('check.status'))->toBe('running');

    // La corrige enseguida: nadie más preguntó, así que se sigue midiendo desde que la contestó.
    $this->travel(10)->minutes();
    $save(['body' => 'De 3 a 5 días hábiles; a Pasto, 8.']);
    $now = $this->actingAs($this->owner)->getJson($url)->json();
    expect($now['question'])->toMatchArray(['answer' => 'De 3 a 5 días hábiles; a Pasto, 8.', 'status' => 'answered'])->and($now['check'])->toBeNull()->and($now['chats'])->toBe(3)
        ->and(($this->in)(fn () => $q->fresh()->answered_at->eq($answered)))->toBeTrue();
    $this->actingAs($this->owner)->postJson($url)->assertStatus(202);
    $asks = ($this->in)(fn () => AgentTestCase::query()->orderByDesc('id')->firstOrFail()->criteria[0]['text']);
    expect($asks)->toContain('a Pasto, 8.');

    // Siguió pasando: vuelve arriba. Al corregirla deja de decirlo y se mide desde hoy.
    $this->travel(8)->days();
    foreach (['Eva', 'Luis', 'Iván'] as $name) {
        $this->passed($this->chatOf($name), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->enabled = false;
    $this->group();
    expect($this->frictions()['data'][0])->toMatchArray(['id' => $q->publicId(), 'kind' => 'again', 'count' => 3]);
    $save(['body' => 'De 3 a 5 días hábiles. A Pasto y a Leticia, 8.']);
    $list = $this->frictions();
    expect($list['data'])->toBe([])->and($list['results'][0])->toMatchArray(['id' => $q->publicId(), 'state' => 'early', 'days' => 0])
        ->and($this->keys($this->brief($this->ws, $this->owner)->all()))->not->toContain('agent_friction_again:'.$q->publicId());
})->with(['una pregunta frecuente' => ['faq'], 'una regla' => ['lesson']]);

it('si borraron lo que se le enseñó, la hoja lo dice y se contesta otra vez', function (string $saveAs) {
    $q = frictionAnswered($this, '');
    $answer = "{$this->api}/agent/questions/{$q->publicId()}/answer";
    $this->actingAs($this->owner)->postJson($answer, ['answer' => 'De 3 a 5 días hábiles.', 'save_as' => $saveAs])->assertOk();
    $url = "{$this->api}/agent/frictions/{$q->publicId()}/check";
    $kept = $this->actingAs($this->owner)->getJson($url)->json('question.result_id');
    // Mientras está, no se contesta dos veces.
    $this->actingAs($this->owner)->postJson($answer, ['answer' => 'Otra cosa.', 'save_as' => 'faq'])->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'ya tiene respuesta']);

    if ($saveAs === 'faq') {
        $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/knowledge/sources/{$kept}")->assertOk();
    } else {
        $this->actingAs($this->owner)->patchJson("{$this->api}/agent/lessons/{$kept}", ['status' => 'dismissed'])->assertOk();
    }
    $ai = FakeAiGateway::install();
    $detail = $this->actingAs($this->owner)->getJson($url)->json();
    expect($detail)->toMatchArray(['gone' => true, 'chats' => 3])->and($detail['question']['answer'])->toBe('De 3 a 5 días hábiles.');
    $this->actingAs($this->owner)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors(['check' => 'Contesta primero la pregunta']);
    expect($ai->requests)->toBe([]);

    $this->actingAs($this->owner)->postJson($answer, ['answer' => 'De 2 a 4 días hábiles.', 'save_as' => 'faq'])->assertOk();
    $again = $this->actingAs($this->owner)->getJson($url)->json();
    expect($again['gone'])->toBeFalse()->and($again['question'])->toMatchArray(['status' => 'answered', 'answer' => 'De 2 a 4 días hábiles.', 'saved_as' => 'faq'])->and($again['question']['result_id'])->not->toBe($kept);
})->with(['una pregunta frecuente' => ['faq'], 'una regla' => ['lesson']]);

it('lo que se unió con otra pregunta frecuente sigue enseñado; lo borrado se puede descartar', function () {
    $q = frictionAnswered($this);
    $url = "{$this->api}/agent/frictions/{$q->publicId()}/check";
    $kept = $this->actingAs($this->owner)->getJson($url)->json('question.result_id');
    $other = ($this->in)(fn () => KnowledgeSource::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'faq', 'title' => 'Entregas', 'question' => '¿Cuánto se demora el envío?', 'body' => 'De 2 a 4 días.', 'status' => 'ready']));
    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/knowledge/sources/{$kept}")->assertOk();
    $now = $this->actingAs($this->owner)->getJson($url)->json();
    expect($now['gone'])->toBeFalse()->and($now['question'])->toMatchArray(['answer' => 'De 2 a 4 días.', 'result_id' => $other->publicId()])->and($now['to'])->toBe('bandeja/agente?seccion=conocimiento&fuente='.$other->publicId());

    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/knowledge/sources/{$other->publicId()}")->assertOk();
    expect($this->actingAs($this->owner)->getJson($url)->json('gone'))->toBeTrue();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/dismiss")->assertOk();
    expect($this->actingAs($this->owner)->getJson($url)->json())->toMatchArray(['gone' => false, 'chats' => 0])->and($this->frictions())->toMatchArray(['data' => [], 'results' => []]);
});

it('desde «Para hoy» se contesta ahí mismo, con la misma cifra, y ofrece probarla', function () {
    $q = frictionAnswered($this, '');
    $key = rawurlencode('agent_friction:'.$q->publicId());
    $opened = $this->actingAs($this->owner)->postJson("{$this->api}/home/brief/{$key}/prepare")->assertOk()->json();
    expect($opened['sheet']['question'])->toMatchArray(['id' => $q->publicId(), 'chats' => 3, 'theme' => 'tus tiempos de entrega', 'save_as' => 'faq']);

    $done = $this->actingAs($this->owner)->postJson("{$this->api}/home/brief/{$key}/apply", ['mode' => 'approve', 'input' => ['answer' => 'De 3 a 5 días hábiles.'], 'seen' => $opened['sheet']['seen']])->assertOk()->json('result');
    expect($done)->toMatchArray(['status' => 'done', 'more' => null, 'to' => 'bandeja/agente?seccion=resumen&freno='.$q->publicId(), 'to_label' => 'Probarla con esos chats'])
        ->and($this->keys($this->brief($this->ws, $this->owner)->all()))->not->toContain('agent_friction:'.$q->publicId());
});

it('desde «Para hoy», sin la IA disponible no ofrece probarla: lleva a lo que sabe', function () {
    $q = frictionAnswered($this, '');
    $key = rawurlencode('agent_friction:'.$q->publicId());
    FakeAiGateway::install()->enabled = false;
    $seen = $this->actingAs($this->owner)->postJson("{$this->api}/home/brief/{$key}/prepare")->assertOk()->json('sheet.seen');
    $done = $this->actingAs($this->owner)->postJson("{$this->api}/home/brief/{$key}/apply", ['mode' => 'approve', 'input' => ['answer' => 'De 3 a 5 días hábiles.'], 'seen' => $seen])->assertOk()->json('result');
    expect($done)->toMatchArray(['status' => 'done', 'to' => 'bandeja/agente?seccion=conocimiento', 'to_label' => 'Ver lo que sabe']);
});

it('los temas que pasa a tu equipo no salen aparte si ya se dice qué frena', function () {
    $insight = fn () => ($this->in)(fn () => Insight::query()->create(['workspace_id' => $this->ws->id, 'detector_key' => 'ai_handoff_topics', 'severity' => 'warning', 'title' => 'Tu agente pasa muchos chats por «Envíos»',
        'facts' => [], 'recommended_action' => [], 'status' => 'new']));
    $insight();
    $loose = fn () => collect($this->brief($this->ws, $this->owner)->all())->contains(fn ($p) => str_contains($p->title, 'pasa muchos chats'));
    expect($loose())->toBeTrue();
    frictionAnswered($this, '');
    expect($loose())->toBeFalse();
    // Sin «Que me pregunte lo que no sabe», el freno no va a «Para hoy» y el hallazgo sigue.
    ($this->in)(fn () => AgentSettings::current($this->ws->id)->forceFill(['learning' => ['ask' => false]])->save());
    expect($loose())->toBeTrue();
});

it('con más chats y más asuntos hace las mismas consultas', function () {
    $ask = function (string $path): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $this->actingAs($this->owner)->getJson("{$this->api}/{$path}")->assertOk();

        return $queries;
    };
    $q = frictionAnswered($this, '');
    $ask('agent/frictions');
    $one = [$ask('agent/frictions'), $ask("agent/frictions/{$q->publicId()}/chats"), $ask('home')];

    $names = ['garantía' => '¿Dan garantía?', 'parqueadero' => '¿Tienen parqueadero?', 'factura' => '¿Me dan factura?'];
    foreach ($names as $about => $asks) {
        for ($i = 0; $i < 8; $i++) {
            $this->passed($this->chatOf(), $asks, query: $about);
        }
    }
    for ($i = 0; $i < 8; $i++) {
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío?', query: 'tiempo de entrega');
    }
    FakeAiGateway::install()->enabled = false;
    $this->group();
    $list = $this->frictions();
    expect($list['data'])->toHaveCount(3)->and(array_column($list['data'], 'count'))->toBe([11, 8, 8]);
    expect($ask('agent/frictions'))->toBeLessThanOrEqual($one[0] + 1)->and($ask("agent/frictions/{$q->publicId()}/chats"))->toBeLessThanOrEqual($one[1])->and($ask('home'))->toBeLessThanOrEqual($one[2] + 2);
});
