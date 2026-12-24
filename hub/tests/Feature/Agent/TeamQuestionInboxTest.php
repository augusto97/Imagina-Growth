<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SetInboxStatus;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Intelligence\Ai\Agent\Actions\NotifyTeamFromChat;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Agent\Support\TeamQuestionFixtures;

/*
 * Lo que ve el equipo cuando la IA le pregunta algo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): la marca y el filtro de la
 * lista, la tarjeta y la historia del chat, el Inicio y los resultados del agente. Los textos no salen de `ai_team_questions`.
 */
uses(TeamQuestionFixtures::class);

beforeEach(function () {
    $this->setUpTeamQuestions();
    $this->list = fn (string $query = '') => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations{$query}")->assertOk()->json();
    $this->detail = fn (): array => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->assertOk()->json();
    $this->asks = function (): TeamQuestion {
        FakeAiGateway::install()->callTool('ask_team', $this->ask(about: 'Quiere el tenis blanco.', options: ['Sí, quedan', 'No, está agotado'], reusable: true))->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
        $this->says('¿Tienen talla 38 en la sede norte?');

        return $this->question();
    };
});

it('la lista marca el chat, «Te preguntan» lo trae y «Por atender» lo pone primero', function () {
    $q = ($this->asks)();
    // Otro chat, más reciente, que también espera a una persona.
    $other = ($this->in)(function () {
        $beto = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Beto', 'phone' => '+573009998877']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $beto->id, 'channel_account_id' => $this->chat()->channel_account_id, 'status' => 'open', 'ai_mode' => 'auto',
            'ai_hold' => 'handoff', 'last_inbound_at' => now()->addMinute(), 'last_message_at' => now()->addMinute(), 'window_expires_at' => now()->addDay()]);
    });
    $mark = ['state' => 'asks', 'count' => 1, 'due_at' => $q->due_at->toIso8601String()];
    $all = ($this->list)();
    expect(collect($all['data'])->pluck('ai_question', 'id')->all())->toBe([$other->publicId() => null, $this->chat()->publicId() => $mark])
        ->and($all['counts']['ai_question'])->toBe(1)->and($all['counts']['needs_person'])->toBe(2);
    expect(collect(($this->list)('?ai_question=1')['data'])->pluck('id')->all())->toBe([$this->chat()->publicId()])
        ->and(collect(($this->list)('?view=needs_person')['data'])->pluck('id')->all())->toBe([$this->chat()->publicId(), $other->publicId()]);
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/badge")->assertOk()->assertJsonPath('waiting', 2)->assertJsonPath('needs_person', 1);

    // En el Inicio: cuántas esperan y cuál es.
    $waiting = $this->actingAs($this->owner)->getJson("{$this->api}/home")->assertOk()->json('conversations.waiting');
    expect($waiting['count'])->toBe(2)->and($waiting['questions'])->toBe(1)
        ->and(collect($waiting['top'])->pluck('asks', 'id')->all())->toBe([$this->chat()->publicId() => true, $other->publicId() => false]);

    // Contestada, ya no espera a nadie.
    FakeAiGateway::install()->reply('Sí, quedan en la sede norte.');
    $this->answer($q, 'Sí, quedan')->assertOk();
    $all = ($this->list)();
    expect($all['counts']['ai_question'])->toBe(0)->and($all['counts']['needs_person'])->toBe(1)->and(collect($all['data'])->pluck('ai_question')->filter()->all())->toBe([])
        ->and(($this->list)('?ai_question=1')['data'])->toBe([]);
});

it('lo que la IA pregunta va antes que quien lleva más tiempo esperando: en el Inicio, en su detalle y en «Atender el siguiente»', function () {
    ($this->asks)();
    $old = ($this->in)(function () {
        $ana = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573009990011']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $ana->id, 'channel_account_id' => $this->chat()->channel_account_id, 'status' => 'open', 'ai_mode' => 'auto',
            'ai_hold' => 'handoff', 'awaiting_since' => now()->subHours(3), 'last_inbound_at' => now()->subHours(3), 'last_message_at' => now()->subHours(3), 'window_expires_at' => now()->addDay()]);
    });
    $order = [$this->chat()->publicId() => true, $old->publicId() => false];
    $waiting = $this->actingAs($this->owner)->getJson("{$this->api}/home")->assertOk()->json('conversations.waiting');
    expect(collect($waiting['top'])->pluck('asks', 'id')->all())->toBe($order)
        ->and(CarbonImmutable::parse($waiting['oldest_since'])->equalTo($old->refresh()->awaiting_since))->toBeTrue();
    expect(collect($this->actingAs($this->owner)->getJson("{$this->api}/home/detail?metric=waiting")->assertOk()->json('rows'))->pluck('asks', 'id')->all())->toBe($order);
    expect(($this->list)()['next_waiting'])->toBe($this->chat()->publicId());
});

it('con más preguntas sin contestar de las que caben en la lista corta, los números y el orden siguen iguales', function () {
    ($this->asks)();
    ($this->in)(fn () => DB::table('ai_team_questions')->insert(array_map(fn () => ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => strtoupper((string) Str::ulid()),
        'question' => 'x', 'reusable' => false, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()], range(1, 501))));
    $all = ($this->list)();
    expect($all['counts']['ai_question'])->toBe(1)->and($all['counts']['needs_person'])->toBe(1)->and($all['next_waiting'])->toBe($this->chat()->publicId());
    expect(collect(($this->list)('?ai_question=1')['data'])->pluck('id')->all())->toBe([$this->chat()->publicId()])
        ->and(collect(($this->list)('?view=needs_person')['data'])->pluck('id')->all())->toBe([$this->chat()->publicId()]);
    $this->actingAs($this->owner)->getJson("{$this->api}/home")->assertOk()->assertJsonPath('conversations.waiting.count', 1)->assertJsonPath('conversations.waiting.questions', 1)
        ->assertJsonPath('conversations.waiting.top.0.asks', true);
    $this->actingAs($this->owner)->getJson("{$this->api}/home/detail?metric=waiting")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.asks', true);
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/badge")->assertOk()->assertJsonPath('questions', 1);
});

it('la tarjeta del chat trae lo que hace falta para contestar y la historia cuenta qué pasó', function () {
    $q = ($this->asks)();
    $detail = ($this->detail)();
    expect($detail['ai_questions'])->toHaveCount(1)->and($detail['ai_questions'][0])->toMatchArray(['id' => $q->publicId(), 'state' => 'asks', 'question' => '¿Hay talla 38 en la sede norte?',
        'context' => 'Quiere el tenis blanco.', 'options' => ['Sí, quedan', 'No, está agotado'], 'remember' => true, 'due_at' => $q->due_at->toIso8601String(), 'answer' => null, 'reason' => null]);
    $asked = collect($detail['events'])->firstWhere('kind', 'team_question');
    expect($asked['actor']['kind'])->toBe('ai')->and($asked['data'])->toBe(['question' => '¿Hay talla 38 en la sede norte?']);

    // Mientras la IA se lo dice al cliente.
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí, quedan dos')->assertOk()->assertJsonPath('ai_questions.0.state', 'telling')->assertJsonPath('ai_questions.0.answered_by', $this->owner->name);
    $answered = collect(($this->detail)()['events'])->firstWhere('kind', 'team_answered');
    expect($answered['actor'])->toBe(['kind' => 'user', 'name' => $this->owner->name])->and($answered['data'])->toBe(['question' => '¿Hay talla 38 en la sede norte?', 'reply' => 'Sí, quedan dos']);

    // Con las 24 horas cerradas le queda a una persona, lista para enviar.
    ($this->in)(fn () => Conversation::query()->whereKey($q->conversation_id)->update(['window_expires_at' => now()->subMinute()]));
    ($this->in)(fn () => (new TellTeamAnswer($this->ws->id, $q->id))->handle(app(SalesAgent::class)));
    $detail = ($this->detail)();
    expect($detail['ai_questions'][0])->toMatchArray(['state' => 'ready', 'answer' => 'Sí, quedan dos', 'reason' => 'window'])
        ->and(($this->list)()['data'][0]['ai_question'])->toBe(['state' => 'ready', 'count' => 1, 'due_at' => null]);

    // Ni los eventos ni los turnos guardan los textos en claro.
    $plain = DB::table('conversation_events')->pluck('data')->implode(' ').DB::table('ai_agent_turns')->pluck('tool_calls')->implode(' ').DB::table('ai_agent_turns')->pluck('validation')->implode(' ');
    expect($plain)->not->toContain('talla 38')->not->toContain('quedan dos')->not->toContain('tenis blanco');
});

it('en modo sugerencia no le pregunta a nadie: el asesor ve qué preguntaría', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['default_mode' => 'assist']));
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    expect(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0)->and(($this->detail)()['ai_suggestion']['asks'])->toBe(['¿Hay talla 38 en la sede norte?'])
        ->and((string) DB::table('ai_agent_turns')->latest('id')->value('validation'))->not->toContain('talla 38');
    FakeAiGateway::install()->callTool('ask_team', $this->ask('¿Abren el domingo?'))->reply('Lo confirmo con el equipo y te cuento por aquí.');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/suggest")->assertOk()->assertJsonPath('asks', ['¿Abren el domingo?']);
});

it('los resultados del agente dicen cuántas preguntó, cuántas contestaron, en cuánto y cuántos chats no tuvo que pasar', function () {
    $q = ($this->asks)();
    $this->travel(4)->minutes();
    FakeAiGateway::install()->reply('Sí, quedan en la sede norte.');
    $this->answer($q, 'Sí, quedan')->assertOk();
    // Otra que nadie contestó, de un agente que ya no está.
    ($this->in)(fn () => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $q->conversation_id, 'question' => '¿Abren el domingo?', 'reusable' => true, 'status' => 'expired',
        'turn_id' => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $q->conversation_id, 'mode' => 'auto', 'is_test' => false, 'status' => 'replied', 'ai_agent_id' => str_repeat('A', 26)])->id]));
    $results = fn (string $query = '') => $this->actingAs($this->owner)->getJson("{$this->api}/agent/performance?days=7{$query}")->assertOk()->json('team_questions');
    expect($results())->toBe(['asked' => 2, 'answered' => 1, 'median_minutes' => 4, 'kept' => 1])
        ->and($results('&agent=main'))->toBe(['asked' => 1, 'answered' => 1, 'median_minutes' => 4, 'kept' => 1]);
});

it('cuando la IA avisa algo del chat, se entera también el equipo de esa cola', function () {
    FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    $this->says('Hola');
    $luis = $this->teammate(name: 'Luis');
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$luis->id], 'method' => 'round_robin']));
    ($this->in)(fn () => Conversation::query()->whereKey($this->chat()->id)->update(['team_id' => $team->id, 'assignee_id' => null]));
    ($this->in)(fn () => app(NotifyTeamFromChat::class)->handle($this->ws, $this->chat(), 'callback', 'Pide que la llamen.'));
    expect(($this->in)(fn () => Notice::query()->where('kind', 'agent.notify')->pluck('user_id')->all()))->toBe([$luis->id]);
});

it('si quien lleva el chat está en pausa, la pregunta les llega también a quienes pueden abrirlo', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->says('Hola');
    ($this->in)(fn () => $this->chat()->forceFill(['assignee_id' => $laura->id])->save());
    $told = fn (): array => ($this->in)(fn () => Notice::query()->where('kind', 'agent.question')->pluck('user_id')->all());

    ($this->asks)();
    expect($told())->toBe([$laura->id]);

    ($this->in)(function () use ($laura) {
        TeamQuestion::query()->update(['status' => 'canceled']);
        Notice::query()->delete();
        app(SetInboxStatus::class)->handle($this->ws->id, $laura->id, TeamStatus::LUNCH, CarbonImmutable::now()->addHour(), null);
    });
    ($this->asks)();
    // Mateo no ve los chats de Laura: a él no.
    expect($told())->toEqualCanonicalizing([$laura->id, $this->owner->id])->and($told())->not->toContain($mateo->id);
});

it('con la app abierta también se enteran: el aviso trae la pregunta y solo sale cuando la IA pregunta', function () {
    $sent = collect();
    Event::listen(InboxUpdated::class, fn (InboxUpdated $e) => $sent->push([$e->reason, $e->broadcastWith()]));
    FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    $this->says('Hola');
    $luis = $this->teammate(name: 'Luis');
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$luis->id], 'method' => 'round_robin']));
    ($this->in)(fn () => Conversation::query()->whereKey($this->chat()->id)->update(['team_id' => $team->id, 'assignee_id' => null]));
    $q = ($this->asks)();
    // Sin dueño, lleva el equipo de la cola: así le suena a quien no ve todos los chats.
    $asked = $sent->where(0, 'question')->values();
    expect($asked)->toHaveCount(1)->and($asked[0][1])->toMatchArray(['conversation' => $this->chat()->publicId(), 'assignee' => null, 'team' => $team->publicId()]);
    $peek = "{$this->api}/inbox/conversations/{$this->chat()->publicId()}/peek";
    $this->actingAs($this->owner)->getJson($peek)->assertOk()->assertJsonPath('question', '¿Hay talla 38 en la sede norte?');
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/badge")->assertOk()->assertJsonPath('questions', 1);

    FakeAiGateway::install()->reply('Sí, quedan en la sede norte.');
    $this->answer($q, 'Sí, quedan')->assertOk();
    expect($sent->where(0, 'question'))->toHaveCount(1)->and($sent->where(0, 'question_done'))->not->toBeEmpty();
    $this->actingAs($this->owner)->getJson($peek)->assertOk()->assertJsonPath('question', null);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/badge")->assertOk()->json())->not->toHaveKey('questions');
});

it('la campana deja de contar la pregunta cuando ya nadie tiene que contestarla', function () {
    $luis = $this->teammate(WorkspaceRole::Admin, 'Luis');
    $q = ($this->asks)();
    $unread = fn (): array => ($this->in)(fn () => Notice::query()->where('kind', 'agent.question')->whereNull('read_at')->pluck('user_id')->all());
    expect($unread())->toEqualCanonicalizing([$this->owner->id, $luis->id]);

    // Con otra pregunta pendiente en el mismo chat, todavía hay algo que contestar.
    $second = ($this->in)(fn () => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $q->conversation_id, 'contact_id' => $q->contact_id, 'question' => '¿Abren el domingo?',
        'reusable' => true, 'status' => 'pending', 'due_at' => now()->addMinutes(15)]));
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí, quedan')->assertOk();
    expect($unread())->toHaveCount(2);
    $this->answer($second, 'No')->assertOk();
    expect($unread())->toBe([])->and(($this->in)(fn () => Notice::query()->where('kind', 'agent.question')->count()))->toBe(2);
});

it('dice qué pasó con «que lo recuerde para otros clientes»', function () {
    Queue::fake([TellTeamAnswer::class]);
    $q = ($this->asks)();
    $this->answer($q, ['answer' => 'Sí, quedan', 'remember' => true])->assertOk()->assertJsonPath('ai_questions.0.learned', 'saved');
    $phone = ($this->in)(fn () => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $q->conversation_id, 'contact_id' => $q->contact_id, 'question' => '¿Quién hace las garantías?',
        'reusable' => true, 'status' => 'pending', 'due_at' => now()->addMinutes(15)]));
    $this->answer($phone, ['answer' => 'Laura, en el 300 123 4567', 'remember' => true])->assertOk()->assertJsonPath('ai_questions.1.learned', null);
});
