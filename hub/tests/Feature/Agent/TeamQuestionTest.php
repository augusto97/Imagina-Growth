<?php

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Notices\Models\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Agent\Support\TeamQuestionFixtures;

/*
 * El agente le pregunta al equipo lo que no sabe y sigue atendiendo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2), de punta a
 * punta con el webhook de Meta: qué pregunta, a quién le llega, hasta cuándo espera y cuándo pasa el chat.
 */
uses(TeamQuestionFixtures::class);

beforeEach(function () {
    $this->setUpTeamQuestions();
});

it('pregunta lo que no sabe, se lo dice al cliente, avisa al equipo y sigue atendiendo', function () {
    $ai = FakeAiGateway::install()
        ->callTool('ask_team', $this->ask(about: 'Quiere el tenis blanco para mañana.', options: ['Sí, quedan', 'No, está agotado'], reusable: false))
        ->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $this->says('Hola, ¿tienen talla 38 en la sede norte?');

    expect($this->received())->toBe(['Déjame confirmarlo con el equipo y te cuento por aquí.']);
    $q = $this->question();
    expect($q->status)->toBe('pending')->and($q->question)->toBe('¿Hay talla 38 en la sede norte?')->and($q->context)->toBe('Quiere el tenis blanco para mañana.')
        ->and($q->options)->toBe(['Sí, quedan', 'No, está agotado'])->and($q->reusable)->toBeFalse()->and($q->outcome)->toBeNull()
        ->and($q->contact_id)->toBe($this->contact->id)->and($q->due_at->diffInMinutes(now(), true))->toBeGreaterThan(14.0)->toBeLessThan(15.1);
    // Lo que se escribe va cifrado.
    $row = DB::table('ai_team_questions')->first();
    expect($row->question)->not->toContain('talla')->and($row->context)->not->toContain('tenis')->and($row->options)->not->toContain('quedan');

    // La IA sigue en el chat y no lo está esperando a nadie más.
    $c = $this->chat();
    expect($c->ai_mode)->toBe('auto')->and($c->ai_hold)->toBeNull()->and($c->status)->not->toBe('closed');
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->status)->toBe('replied')->and($q->turn_id)->toBe($turn->id)->and($turn->validation['team_questions'])->toBe([$q->publicId()]);

    // El aviso trae la pregunta, abre el chat con la tarjeta y tiene el botón de responder.
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'agent.question')->sole());
    expect($notice->title)->toBe('Ana pregunta algo que la IA no sabe')->and($notice->body)->toBe('¿Hay talla 38 en la sede norte?')
        ->and($notice->url)->toEndWith('/bandeja/'.$c->publicId().'?accion=contestar')->and($notice->subject_id)->toBe($c->id);
    $push = collect($this->push->sent)->first(fn (array $p) => str_contains((string) $p['title'], 'pregunta algo'));
    expect($push['body'])->toBe('¿Hay talla 38 en la sede norte?')->and(collect($push['actions'])->pluck('action')->all())->toBe(['answer'])
        ->and($push['tag'])->toBe('pregunta-'.$c->publicId()); // un mensaje nuevo del cliente no la tapa

    // La historia lleva la pregunta por su id, nunca el texto.
    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'team_question')->sole()->data))->toBe(['question' => $q->publicId()]);

    // El prompt lo explica y ofrece la herramienta.
    expect($ai->requests[0]['tools'])->toContain('ask_team')
        ->and($ai->requests[0]['request']->system)->toContain('pregúntaselo al equipo con ask_team')->not->toContain('di que lo confirmas con el equipo y pasa la conversación');
});

it('mientras espera contesta lo demás, no repite la pregunta y dice que sigue esperando', function () {
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');

    $ai = FakeAiGateway::install()->reply('Sí, hacemos envíos a todo el país.');
    $this->says('¿Y hacen envíos?');
    expect(last($this->received()))->toBe('Sí, hacemos envíos a todo el país.');
    $context = json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($context)->toContain('Ya le preguntaste al equipo: «¿Hay talla 38 en la sede norte?»')->toContain('No des ese dato');

    // Insiste: el modelo vuelve a llamar la herramienta y no sale otra pregunta ni otro aviso.
    FakeAiGateway::install()->callTool('ask_team', $this->ask('¿En la sede norte hay talla 38?'))->reply('Sigo esperando la respuesta del equipo; te cuento por aquí apenas la tenga.');
    $this->says('¿Y la talla?');
    expect(last($this->received()))->toBe('Sigo esperando la respuesta del equipo; te cuento por aquí apenas la tenga.')
        ->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(1)
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'agent.question')->count()))->toBe(1);
});

it('una promesa sin pregunta se corrige, y si insiste el chat pasa a una persona', function () {
    // Prometió, se le pide que pregunte y pregunta.
    $ai = FakeAiGateway::install()->reply('Lo confirmo con el equipo y te cuento por aquí.')
        ->callTool('ask_team', $this->ask())->reply('Lo confirmo con el equipo y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    expect($ai->requests)->toHaveCount(2)->and(json_encode($ai->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('nadie del equipo quedó avisado')
        ->and($this->received())->toBe(['Lo confirmo con el equipo y te cuento por aquí.'])->and($this->question()->status)->toBe('pending');

    // Otro chat: insiste en prometer y nadie quedó avisado. Una persona se entera y el cliente recibe esa misma respuesta.
    ($this->in)(fn () => TeamQuestion::query()->delete());
    FakeAiGateway::install()->reply('Lo confirmo y te cuento por aquí.')->reply('Ya lo reviso con el equipo y te aviso.');
    $this->says('¿Y tienen garantía?');
    $c = $this->chat();
    expect(last($this->received()))->toBe('Lo confirmo y te cuento por aquí.')->and($c->ai_mode)->toBe('off')->and($c->handoff_reason)->toBe('needs_person')
        ->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0);
});

it('al cliente se le dice aunque el modelo pregunte y no lo escriba', function () {
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Sí, hacemos envíos a Cali.');
    $this->says('¿Hacen envíos a Cali? ¿Y tienen talla 38 en la sede norte?');
    expect($this->received())->toBe(['Sí, hacemos envíos a Cali. Lo demás lo confirmo con el equipo y te cuento por aquí.']);

    ($this->in)(fn () => TeamQuestion::query()->delete());
    FakeAiGateway::install()->callTool('ask_team', $this->ask('¿Abren los domingos en la sede norte?'))->reply('');
    $this->says('¿Abren los domingos en la sede norte?');
    expect(last($this->received()))->toBe('Déjame confirmarlo con el equipo y te cuento por aquí.')->and($this->question()->status)->toBe('pending');
});

it('un «te confirmo si quedan» no pide consultar la tienda, pero «sí quedan» sí', function () {
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Déjame confirmar con el equipo si quedan en la sede norte y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    expect($this->received())->toBe(['Déjame confirmar con el equipo si quedan en la sede norte y te cuento por aquí.']);

    $ai = FakeAiGateway::install()->reply('Sí quedan, te lo confirmo con el equipo.')->reply('Sigo confirmándolo con el equipo; te cuento por aquí apenas me digan.');
    $this->says('¿Pero sí hay o no?');
    expect($ai->requests)->toHaveCount(2)->and(last($this->received()))->toBe('Sigo confirmándolo con el equipo; te cuento por aquí apenas me digan.');
});

it('con dos sin contestar, o cinco en el día, el chat pasa a una persona con lo que falta', function () {
    foreach (['¿Hay talla 38 en la sede norte?', '¿Reciben mascotas en el local?'] as $n => $question) {
        FakeAiGateway::install()->callTool('ask_team', $this->ask($question))->reply('Lo confirmo con el equipo y te cuento por aquí.');
        $this->says("Pregunta {$n}: {$question}");
    }
    expect(($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->count()))->toBe(2);

    FakeAiGateway::install()->callTool('ask_team', $this->ask('¿Se puede pagar en dólares?', 'Viaja mañana y paga en efectivo.'))->reply('Alguien del equipo sigue contigo para eso.');
    $this->says('¿Y puedo pagar en dólares?');
    $c = $this->chat();
    expect($c->ai_mode)->toBe('off')->and($c->handoff_reason)->toBe('needs_person')
        ->and($c->handoff_summary)->toContain('Viaja mañana y paga en efectivo.')->toContain('«¿Se puede pagar en dólares?»')->toContain('«¿Hay talla 38 en la sede norte?»')
        ->and(last($this->received()))->toBe('Alguien del equipo sigue contigo para eso.');
    // Quien tomó el chat ya las tiene en el resumen: dejan de esperar.
    expect(($this->in)(fn () => TeamQuestion::query()->pluck('status')->unique()->all()))->toBe(['taken']);
});

it('sin a quién preguntarle, el chat pasa a una persona como antes', function () {
    DB::table('workspace_user')->where('workspace_id', $this->ws->id)->update(['role' => 'analyst']);
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Alguien del equipo te contesta eso.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    expect($this->chat()->handoff_reason)->toBe('needs_person')->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0);
});

it('con «Te pasa el chat» todo queda como antes: sin herramienta y con el mismo prompt', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['handoff_rules' => json_encode(['unknown_answer' => 'handoff'] + AgentSettings::defaultHandoff())]));
    $ai = FakeAiGateway::install()->reply('Con gusto, Ana.');
    $this->says('Hola');
    expect($ai->requests[0]['tools'])->not->toContain('ask_team')
        ->and($ai->requests[0]['request']->system)->toContain('no lo supongas: di que lo confirmas con el equipo y pasa la conversación (needs_person)')->not->toContain('ask_team');
});

it('si el cliente escribe mientras se redacta, no queda una pregunta suelta: la hace el turno que contesta todo', function () {
    $second = null;
    FakeAiGateway::install()
        ->callTool('ask_team', $this->ask())
        ->during(function () use (&$second) {
            $second = $this->arrives('Y la quiero en rojo');
        })
        ->reply('Lo confirmo con el equipo y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    expect($this->received())->toBe([])->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0)
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'agent.question')->count()))->toBe(0);

    FakeAiGateway::install()->callTool('ask_team', $this->ask('¿Hay talla 38 en rojo en la sede norte?'))->reply('Confirmo con el equipo lo de la talla en rojo y te cuento por aquí.');
    $this->attend($second);
    expect($this->received())->toBe(['Confirmo con el equipo lo de la talla en rojo y te cuento por aquí.'])->and($this->question()->question)->toBe('¿Hay talla 38 en rojo en la sede norte?');
});

it('mientras espera, no le pregunta «¿Sigues ahí?», ni sale un seguimiento, ni se cierra solo', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['follow_up' => json_encode(['enabled' => true, 'steps' => [4], 'best_hour' => false] + FollowUpRules::starter())]));
    $this->ws->forceFill(['settings' => ['inbox' => ['service' => ServiceLevel::normalize(['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 2, 'close_hours' => 3]])]]])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'America/Bogota'));
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    ($this->in)(fn () => TeamQuestion::query()->update(['due_at' => now()->addDays(3)])); // esperan más de lo normal
    $ai = FakeAiGateway::install();
    foreach ([3, 3, 3] as $hours) {
        $this->travel($hours)->hours();
        $this->artisan('igr:inbox:idle')->assertSuccessful();
        $this->artisan('igr:agent:follow-ups')->assertSuccessful();
    }
    $plan = fn () => ($this->in)(fn () => FollowUpPlan::for($this->ws, $this->chat(), AgentFollowUp::rules(AgentConfig::published($this->ws->id), $this->chat())));
    expect($this->received())->toHaveCount(1)->and($ai->requests)->toBe([])->and($this->chat()->status)->toBe('open')->and($plan()->stopped)->toBe('promise');

    // Al resolverse, el chat vuelve a contar como cualquiera.
    ($this->in)(fn () => TeamQuestion::query()->update(['status' => 'answered', 'outcome' => 'told']));
    expect($plan()->stopped)->toBeNull();
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['follow_up' => null]));
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect($this->received())->toHaveCount(2);
});

it('la IA no cierra el chat si le quedó debiendo una respuesta', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['organize' => json_encode(['close' => ['enabled' => true]])]));
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->callTool('close_conversation', ['reason' => 'Ya tiene lo que necesitaba.'])->reply('Déjame confirmarlo con el equipo y te cuento por aquí. ¡Feliz día!');
    $this->says('¿Tienen talla 38 en la sede norte? Gracias, eso era todo');
    expect($this->chat()->status)->not->toBe('closed')->and($this->question()->status)->toBe('pending');
});

it('los ajustes: qué hace cuando no sabe algo y cuánto espera', function () {
    $save = fn (array $rules) => $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'handoff_rules' => ['keywords' => [], 'intents' => []] + $rules]);
    $save(['unknown_answer' => 'ask_team', 'team_wait_minutes' => 60])->assertOk()->assertJsonPath('settings.handoff_rules.team_wait_minutes', 60);
    FakeAiGateway::install()->callTool('ask_team', $this->ask())->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    expect($this->question()->due_at->diffInMinutes(now(), true))->toBeGreaterThan(59.0)->toBeLessThan(60.1);
    $save(['team_wait_minutes' => 7])->assertStatus(422);
    $save(['unknown_answer' => 'adivina'])->assertStatus(422);
    $save(['unknown_answer' => 'handoff'])->assertOk()->assertJsonPath('settings.handoff_rules.unknown_answer', 'handoff');
});
