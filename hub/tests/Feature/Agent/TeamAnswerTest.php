<?php

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\Actions\ExpireTeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Agent\Support\TeamQuestionFixtures;

/*
 * Lo que pasa cuando el equipo contesta, o no contesta (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): al cliente no le llega un
 * dato que nadie confirmó, ni dos veces la misma respuesta, ni silencio después de «te confirmo».
 */
uses(TeamQuestionFixtures::class);

beforeEach(function () {
    $this->setUpTeamQuestions();
    // El cliente preguntó algo que la IA no sabe y el equipo ya tiene la pregunta.
    $this->asked = function (string $question = '¿Hay talla 38 en la sede norte?', bool $reusable = false, ?string $about = null): TeamQuestion {
        FakeAiGateway::install()->callTool('ask_team', $this->ask($question, $about, null, $reusable))->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
        $this->says($question);

        return $this->question();
    };
    $this->fresh = fn (TeamQuestion $q): TeamQuestion => ($this->in)(fn () => TeamQuestion::query()->findOrFail($q->id));
    $this->tell = function (TeamQuestion $q): void {
        ($this->in)(fn () => (new TellTeamAnswer($this->ws->id, $q->id))->handle(app(SalesAgent::class)));
    };
});

it('alguien contesta y la IA le da la respuesta al cliente con sus palabras', function () {
    $q = ($this->asked)();
    $ai = FakeAiGateway::install()->reply('¡Buenas noticias! Sí quedan en la sede norte, dos pares. ¿Te separo uno?');
    $r = $this->answer($q, 'Sí, quedan 2 pares')->assertOk();

    expect(last($this->received()))->toBe('¡Buenas noticias! Sí quedan en la sede norte, dos pares. ¿Te separo uno?')->and($this->received())->toHaveCount(2);
    $q = ($this->fresh)($q);
    expect($q->status)->toBe('answered')->and($q->answer)->toBe('Sí, quedan 2 pares')->and($q->answered_by)->toBe($this->owner->id)->and($q->outcome)->toBe('told')
        ->and($r->json('id'))->toBe($this->chat()->publicId());
    // La respuesta va en la última nota, nunca en las instrucciones, y la pregunta también.
    $request = $ai->requests[0]['request'];
    expect(json_encode($request->messages, JSON_UNESCAPED_UNICODE))->toContain('Sí, quedan 2 pares')->toContain('¿Hay talla 38 en la sede norte?')
        ->and($request->system)->not->toContain('quedan 2 pares');
    // La IA sigue atendiendo y en la historia queda quién contestó.
    $c = $this->chat();
    expect($c->ai_mode)->toBe('auto')->and($c->awaiting_since)->toBeNull()
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'team_answered')->sole()->actor))->toBe($this->owner->id);
    // El turno con el que volvió no se confunde con la respuesta a un mensaje del cliente.
    $turn = ($this->in)(fn () => AgentTurn::query()->orderByDesc('id')->first());
    expect($turn->status)->toBe('replied')->and($turn->inbound_message_id)->toBeNull()->and($q->reply_turn_id)->toBe($turn->id);
});

it('una cifra que nadie confirmó no sale: ni en la respuesta ni la que la IA le agrega', function () {
    $q = ($this->asked)('¿Cuánto cuesta el envío a Leticia?');
    // Contestaron 25.000 y la IA escribe otra cifra: se corrige con lo que dijo la persona.
    $ai = FakeAiGateway::install()->reply('El envío a Leticia cuesta $18.000 y llega en 3 días.')->reply('El envío a Leticia cuesta $25.000.');
    $this->answer($q, '25 mil')->assertOk();
    expect($ai->requests)->toHaveCount(2)->and(last($this->received()))->toBe('El envío a Leticia cuesta $25.000.');

    // Si insiste, no sale nada: la respuesta queda lista para la persona.
    $q = ($this->asked)('¿Y el envío a Mitú?');
    FakeAiGateway::install()->reply('El envío a Mitú cuesta $18.000.')->reply('El envío a Mitú cuesta $19.000.')->reply('El envío a Mitú cuesta $19.000.');
    $this->answer($q, 'No llegamos hasta allá')->assertOk();
    $c = $this->chat();
    expect(implode(' ', $this->received()))->not->toContain('18.000')->not->toContain('19.000')
        ->and(($this->fresh)($q)->outcome)->toBe('team')->and(($this->fresh)($q)->outcome_reason)->toBe('ai')
        ->and($c->handoff_reason)->toBe('answer_not_sent')->and($c->handoff_summary)->toContain('No llegamos hasta allá')->and($c->awaiting_since)->not->toBeNull();
});

it('dos personas contestan a la vez: gana la primera y a la otra se le dice quién y qué', function () {
    $q = ($this->asked)();
    $pedro = $this->teammate(name: 'Pedro');
    $this->giveChatTo($pedro);
    FakeAiGateway::install()->reply('Sí quedan en la sede norte.');
    $this->answer($q, 'Sí quedan', $pedro)->assertOk();
    $this->answer($q, 'No, está agotada')->assertStatus(409)
        ->assertJsonPath('error', 'resolved')->assertJsonPath('answer', 'Sí quedan')->assertJsonPath('message', 'Pedro ya contestó: «Sí quedan».');
    expect($this->received())->toHaveCount(2)->and(($this->fresh)($q)->answered_by)->toBe($pedro->id);

    // Dos toques en el botón: la misma respuesta de la misma persona no molesta ni sale otra vez.
    $this->answer($q, 'Sí quedan', $pedro)->assertOk();
    expect($this->received())->toHaveCount(2)->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'team_answered')->count()))->toBe(1);
});

it('contestar justo cuando vence: gana quien llega primero y nunca salen las dos cosas', function () {
    // Vence primero: el cliente se entera, el chat pasa a una persona y quien contestaba lo sabe.
    $q = ($this->asked)();
    $this->travel(16)->minutes();
    expect(($this->in)(fn () => app(ExpireTeamQuestion::class)->handle($q)))->toBe('handoff');
    $this->answer($q, 'Sí quedan')->assertStatus(409)->assertJsonPath('status', 'expired');
    $c = $this->chat();
    expect(last($this->received()))->toBe('Todavía no tengo la respuesta. Le pasé tu conversación a una persona del equipo para que te conteste.')
        ->and($c->ai_mode)->toBe('off')->and($c->handoff_reason)->toBe('no_team_answer')->and($c->handoff_summary)->toContain('¿Hay talla 38 en la sede norte?');

    // Contestan primero, pasado el plazo pero antes de que corra el comando: vale.
    ($this->in)(fn () => app(UpdateConversation::class)->aiMode($this->chat(), 'auto', $this->owner->id));
    $q = ($this->asked)('¿Reciben mascotas en el local?');
    $this->travel(16)->minutes();
    FakeAiGateway::install()->reply('Sí, las mascotas son bienvenidas.');
    $this->answer($q, 'Sí, son bienvenidas')->assertOk();
    expect(($this->in)(fn () => app(ExpireTeamQuestion::class)->handle($q)))->toBe('skipped')->and(last($this->received()))->toBe('Sí, las mascotas son bienvenidas.');
});

it('un pago solo se da por bueno si una persona lo confirma, y si el agente dice que lo verifican, alguien se entera', function () {
    // Sin comprobante y sin preguntar: sale el texto fijo y al equipo le llega la pregunta de verdad.
    FakeAiGateway::install()->reply('¡Listo! Tu pago quedó confirmado.')->reply('Sí, ya recibimos tu pago.');
    $this->says('Ya te pagué por Nequi, ¿me confirmas?');
    $q = $this->question();
    expect(last($this->received()))->toBe('Nuestro equipo verifica los pagos y te avisamos apenas quede confirmado.')
        ->and($q->question)->toBe('¿Ya llegó el pago que dice que hizo?')->and($q->context)->toBe('Escribió: «Ya te pagué por Nequi, ¿me confirmas?»')
        ->and($q->options)->toBe(['Sí, ya llegó', 'Todavía no ha llegado'])->and($this->chat()->ai_mode)->toBe('auto');

    // Contestan que no: lo dice sin darlo por bueno.
    FakeAiGateway::install()->reply('Todavía no nos ha llegado tu pago. ¿Me compartes el comprobante?');
    $this->answer($q, 'Todavía no ha llegado')->assertOk();
    expect(last($this->received()))->toBe('Todavía no nos ha llegado tu pago. ¿Me compartes el comprobante?');

    // Contestan que sí: ahora sí lo puede decir.
    FakeAiGateway::install()->callTool('ask_team', $this->ask('¿Ya entró la transferencia de $85.000?', null, ['Sí', 'No']))->reply('Lo confirmo con el equipo y te cuento por aquí.');
    $this->says('Te acabo de transferir los 85 mil');
    FakeAiGateway::install()->reply('¡Listo! Tu pago de $85.000 ya quedó confirmado. Te enviamos el pedido hoy.');
    $this->answer($this->question(), 'Sí')->assertOk();
    expect(last($this->received()))->toBe('¡Listo! Tu pago de $85.000 ya quedó confirmado. Te enviamos el pedido hoy.');
});

it('el comando de cada minuto vence las que nadie contestó, con un solo mensaje, y no antes', function () {
    $a = ($this->asked)('¿Hay talla 38 en la sede norte?', reusable: false);
    $b = ($this->asked)('¿Reciben mascotas en el local?', reusable: true, about: 'Va a ir con su perro.');
    $this->travel(10)->minutes();
    Artisan::call('igr:agent:team-questions');
    expect(($this->fresh)($a)->status)->toBe('pending');
    $this->travel(10)->minutes();
    $before = count($this->received());
    Artisan::call('igr:agent:team-questions');
    Artisan::call('igr:agent:team-questions');
    $c = $this->chat();
    expect(($this->fresh)($a)->status)->toBe('expired')->and(($this->fresh)($b)->status)->toBe('expired')
        ->and(count($this->received()) - $before)->toBe(1)->and($c->handoff_summary)->toContain('¿Hay talla 38 en la sede norte?')->toContain('¿Reciben mascotas en el local?')->toContain('Va a ir con su perro.')
        ->and($c->awaiting_since)->not->toBeNull()
        // La que serviría para otros clientes queda en «Preguntas sin responder»; la de hoy no.
        ->and(($this->in)(fn () => KnowledgeGap::query()->pluck('question')->all()))->toBe(['¿Reciben mascotas en el local?']);
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'conversation.handoff')->sole());
    expect($notice->body)->toBe('Nadie contestó a tiempo lo que la IA le preguntó al equipo.');
});

it('si el agente está escribiendo en ese chat cuando vence, espera al minuto siguiente', function () {
    $q = ($this->asked)();
    $this->travel(16)->minutes();
    $lock = Cache::lock('igr-agent:conversation:'.$q->conversation_id, 30);
    $lock->get();
    expect(($this->in)(fn () => app(ExpireTeamQuestion::class)->handle($q)))->toBe('busy')->and(($this->fresh)($q)->status)->toBe('pending');
    $lock->release();
    expect(($this->in)(fn () => app(ExpireTeamQuestion::class)->handle($q)))->toBe('handoff');
});

it('si el proceso se cae al vencer, el cliente igual se entera, una sola vez', function () {
    $q = ($this->asked)();
    $this->travel(16)->minutes();
    $this->sendingBreaksOnce();
    Artisan::call('igr:agent:team-questions');
    expect(($this->fresh)($q)->status)->toBe('pending')->and($this->received())->toHaveCount(1)->and($this->chat()->handoff_reason)->toBeNull();
    Artisan::call('igr:agent:team-questions');
    Artisan::call('igr:agent:team-questions');
    expect(($this->fresh)($q)->status)->toBe('expired')->and($this->received())->toHaveCount(2)->and($this->chat()->handoff_reason)->toBe('no_team_answer')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'team_question_expired')->count()))->toBe(1);
});

it('alguien toma el chat justo antes: la IA no escribe y la respuesta queda para quien atiende', function () {
    $q = ($this->asked)();
    $pedro = $this->teammate(name: 'Pedro');
    // Pedro toma el chat mientras la IA redacta la respuesta de la dueña.
    FakeAiGateway::install()->during(fn () => ($this->in)(fn () => app(UpdateConversation::class)->take($this->chat(), $pedro->id)))->reply('Sí quedan en la sede norte.');
    $this->answer($q, 'Sí quedan')->assertOk();
    $c = $this->chat();
    expect($this->received())->toHaveCount(1)->and(($this->fresh)($q)->outcome)->toBe('team')->and(($this->fresh)($q)->outcome_reason)->toBe('taken')
        ->and($c->assignee_id)->toBe($pedro->id)->and($c->ai_mode)->toBe('off')->and($c->awaiting_since)->not->toBeNull();

    // Antes de contestar: la pregunta se cierra y a quien contesta tarde se le dice, sin tocar el chat.
    ($this->in)(fn () => app(UpdateConversation::class)->aiMode($this->chat(), 'auto', $this->owner->id));
});

it('tomar el chat o apagar la IA cierra la pregunta y el cliente vuelve a esperar a una persona', function (string $how, string $status) {
    $q = ($this->asked)();
    expect($this->chat()->awaiting_since)->toBeNull();
    ($this->in)(fn () => $how === 'take' ? app(UpdateConversation::class)->take($this->chat(), $this->owner->id) : app(UpdateConversation::class)->aiMode($this->chat(), $how, $this->owner->id));
    expect(($this->fresh)($q)->status)->toBe($status)->and($this->chat()->awaiting_since)->not->toBeNull();
    $this->answer($q, 'Sí quedan')->assertStatus(409)->assertJsonPath('status', $status);
    expect($this->received())->toHaveCount(1);
    $this->travel(20)->minutes();
    Artisan::call('igr:agent:team-questions');
    expect($this->received())->toHaveCount(1);
})->with([['take', 'taken'], ['off', 'canceled'], ['assist', 'canceled']]);

it('si una persona escribe, no se le vuelve a preguntar a nadie y la IA no repite', function () {
    $q = ($this->asked)();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/messages", ['type' => 'text', 'text' => 'Hola Ana, sí queda talla 38 en la sede norte', 'client_id' => (string) Str::uuid()])->assertSuccessful();
    expect(($this->fresh)($q)->status)->toBe('taken')->and($this->chat()->ai_mode)->toBe('off');

    // «Que siga la IA»: lo que la persona no contestó sigue esperando; lo que sí, ya no.
    ($this->in)(fn () => app(UpdateConversation::class)->aiMode($this->chat(), 'auto', $this->owner->id));
    $q = ($this->asked)('¿Reciben mascotas en el local?');
    $send = fn (string $text) => $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/messages", ['type' => 'text', 'text' => $text, 'keep_ai' => true, 'client_id' => (string) Str::uuid()])->assertSuccessful();
    $send('Tu pedido ya está en camino');
    expect(($this->fresh)($q)->status)->toBe('pending');
    $send('Y claro que sí, recibimos mascotas en el local');
    expect(($this->fresh)($q)->status)->toBe('taken')->and($this->chat()->ai_mode)->toBe('auto');
});

it('el cliente escribe mientras la IA redacta: su turno contesta las dos cosas y la respuesta va una sola vez', function (string $draft) {
    $q = ($this->asked)();
    $second = null;
    Queue::fake([TellTeamAnswer::class, RunConversationAgent::class]);
    FakeAiGateway::install()->during(function () use (&$second) {
        $second = $this->arrives('¿Y tienen en rojo?');
    })->reply($draft)->reply($draft);
    $this->answer($q, 'Sí, quedan 2 pares')->assertOk();
    ($this->tell)($q);
    // Lo que redactó no contesta lo último: no sale, y vuelve a mirar.
    expect($this->received())->toHaveCount(1)->and(($this->fresh)($q)->outcome)->toBeNull();
    Queue::assertPushed(TellTeamAnswer::class, 2);

    // El turno del mensaje nuevo lleva la respuesta y contesta lo demás.
    $ai = FakeAiGateway::install()->reply('Sí quedan 2 pares de talla 38 en la sede norte. En rojo no los manejamos.');
    $this->attend($second);
    expect(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('El equipo ya contestó')
        ->and(($this->fresh)($q)->outcome)->toBe('told');
    // El trabajo que volvía a mirar no encuentra nada que decir.
    $ai = FakeAiGateway::install();
    ($this->tell)($q);
    expect($ai->requests)->toBe([])->and($this->received())->toHaveCount(2);
})->with(['ya la había escrito bien' => 'Sí, quedan 2 pares en la sede norte.', 'todavía no la decía' => 'Con mucho gusto, Ana.']);

it('si el turno del cliente no la da, se le pide; si insiste en no darla, la da después', function () {
    $q = ($this->asked)();
    $second = $this->arrives('Listo, gracias. ¿Y hacen envíos?');
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí, quedan 2 pares')->assertOk();
    $ai = FakeAiGateway::install()->reply('Sí, hacemos envíos a todo el país.')->reply('Hacemos envíos a todo el país, con gusto.');
    $this->attend($second);
    expect($ai->requests)->toHaveCount(2)->and(json_encode($ai->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Falta decirle a la persona lo que el equipo ya contestó')
        ->and(($this->fresh)($q)->outcome)->toBeNull();
    FakeAiGateway::install()->reply('Y te confirmo que sí quedan 2 pares de talla 38 en la sede norte.');
    ($this->tell)($q);
    expect(last($this->received()))->toBe('Y te confirmo que sí quedan 2 pares de talla 38 en la sede norte.')->and(($this->fresh)($q)->outcome)->toBe('told');
});

it('la IA falla o no tiene cupo: el cliente no recibe el texto de la persona ni se queda esperando', function () {
    // Sin cupo: de una vez a quien contestó.
    $q = ($this->asked)();
    FakeAiGateway::install()->failWith('budget');
    $this->answer($q, 'Sí quedan')->assertOk();
    $c = $this->chat();
    expect($this->received())->toHaveCount(1)->and(($this->fresh)($q)->outcome)->toBe('team')->and(($this->fresh)($q)->outcome_reason)->toBe('ai')
        ->and($c->ai_hold)->toBe('handoff')->and($c->handoff_reason)->toBe('answer_not_sent')->and($c->handoff_summary)->toContain('Sí quedan')->and($c->awaiting_since)->not->toBeNull();

    // La IA vuelve y el cliente escribe: se la da ella y el chat deja de esperar a una persona.
    FakeAiGateway::install()->reply('Sí quedan de talla 38 en la sede norte.');
    $this->says('¿Me averiguaste?');
    $c = $this->chat();
    expect(last($this->received()))->toBe('Sí quedan de talla 38 en la sede norte.')->and(($this->fresh)($q)->outcome)->toBe('told')
        ->and($c->ai_hold)->toBeNull()->and($c->handoff_reason)->toBeNull();
});

it('una falla pasajera se vuelve a intentar dos veces antes de dejársela a una persona', function () {
    $q = ($this->asked)();
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí quedan')->assertOk();
    foreach ([1, 2] as $try) {
        FakeAiGateway::install()->failWith('provider');
        ($this->in)(fn () => (new TellTeamAnswer($this->ws->id, $q->id, null, $try, $try - 1))->handle(app(SalesAgent::class)));
        expect(($this->fresh)($q)->outcome)->toBeNull();
    }
    FakeAiGateway::install()->failWith('provider');
    ($this->in)(fn () => (new TellTeamAnswer($this->ws->id, $q->id, null, 3, 2))->handle(app(SalesAgent::class)));
    expect(($this->fresh)($q)->outcome)->toBe('team')->and($this->received())->toHaveCount(1);
});

it('con la ventana de WhatsApp cerrada no se manda nada solo: queda lista para quien contestó', function () {
    $q = ($this->asked)();
    ($this->in)(fn () => Conversation::query()->whereKey($q->conversation_id)->update(['window_expires_at' => now()->subMinute()]));
    $ai = FakeAiGateway::install();
    $this->answer($q, 'Sí quedan')->assertOk();
    $c = $this->chat();
    expect($ai->requests)->toBe([])->and($this->received())->toHaveCount(1)->and(($this->fresh)($q)->outcome_reason)->toBe('window')
        ->and($c->handoff_reason)->toBe('answer_not_sent')->and($c->ai_mode)->toBe('auto');

    // Cierra mientras redacta: tampoco.
    ($this->in)(fn () => Conversation::query()->whereKey($q->conversation_id)->update(['window_expires_at' => now()->addDay()]));
    ($this->in)(fn () => TeamQuestion::query()->whereKey($q->id)->update(['outcome' => null, 'outcome_reason' => null]));
    FakeAiGateway::install()->during(fn () => ($this->in)(fn () => Conversation::query()->whereKey($q->conversation_id)->update(['window_expires_at' => now()->subMinute()])))->reply('Sí quedan.');
    ($this->tell)($q);
    expect($this->received())->toHaveCount(1)->and(($this->fresh)($q)->outcome)->toBe('team');
});

it('el proceso se cae después de enviar: la respuesta no sale dos veces', function () {
    $q = ($this->asked)();
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí quedan')->assertOk();
    FakeAiGateway::install()->reply('Sí quedan de talla 38 en la sede norte.');
    ($this->tell)($q);
    // Como si no hubiera alcanzado a anotar que ya la dio.
    ($this->in)(fn () => TeamQuestion::query()->whereKey($q->id)->update(['outcome' => null]));
    $ai = FakeAiGateway::install();
    ($this->tell)($q);
    expect($ai->requests)->toBe([])->and($this->received())->toHaveCount(2)->and(($this->fresh)($q)->outcome)->toBe('told');

    // Y si se cayó antes de enviar, sale.
    ($this->in)(fn () => TeamQuestion::query()->whereKey($q->id)->update(['outcome' => null, 'reply_turn_id' => strtolower('01HZZZZZZZZZZZZZZZZZZZZZZZ')]));
    ($this->in)(fn () => Message::query()->where('direction', 'out')->where('idempotency_key', 'like', 'agent:%')->orderByDesc('id')->limit(1)->delete());
    FakeAiGateway::install()->reply('Sí quedan de talla 38 en la sede norte.');
    ($this->tell)($q);
    expect($this->received())->toHaveCount(3);
});

it('el mensaje con la respuesta no llega: vuelve a quedar para una persona', function () {
    $q = ($this->asked)();
    FakeAiGateway::install()->reply('Sí quedan de talla 38 en la sede norte.');
    $this->answer($q, 'Sí quedan')->assertOk();
    expect(($this->fresh)($q)->outcome)->toBe('told');
    ($this->in)(function () {
        $m = Message::query()->where('direction', 'out')->orderByDesc('id')->first();
        $m->forceFill(['status' => 'failed', 'error_code' => '131026'])->save();
        app(Undelivered::class)->handle($m);
    });
    expect(($this->fresh)($q)->outcome)->toBe('team')->and(($this->fresh)($q)->outcome_reason)->toBe('channel')->and($this->chat()->awaiting_since)->not->toBeNull();
});

it('si el trabajo se perdió, el comando se la deja a una persona', function () {
    $q = ($this->asked)();
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí quedan')->assertOk();
    $this->travel(5)->minutes();
    Artisan::call('igr:agent:team-questions');
    expect(($this->fresh)($q)->outcome)->toBeNull();
    $this->travel(8)->minutes();
    Artisan::call('igr:agent:team-questions');
    expect(($this->fresh)($q)->outcome)->toBe('team')->and($this->chat()->handoff_reason)->toBe('answer_not_sent');
});

it('cerrar el chat deja de esperar y «Deshacer» lo devuelve', function () {
    $q = ($this->asked)();
    ($this->in)(fn () => app(UpdateConversation::class)->status($this->chat(), 'closed', $this->owner->id));
    expect(($this->fresh)($q)->status)->toBe('canceled');
    $this->answer($q, 'Sí quedan')->assertStatus(409);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/undo", ['kind' => 'status', 'expect' => 'closed', 'restore' => 'open'])->assertSuccessful();
    expect(($this->fresh)($q)->status)->toBe('pending');
});

it('devolverle el chat a la IA hace que diga lo que quedó pendiente', function () {
    $q = ($this->asked)();
    ($this->in)(fn () => TeamQuestion::query()->whereKey($q->id)->update(['status' => 'answered', 'answer' => null, 'answered_at' => now(), 'answered_by' => $this->owner->id]));
    ($this->in)(fn () => TeamQuestion::query()->findOrFail($q->id)->forceFill(['answer' => 'Sí quedan'])->save());
    ($this->in)(fn () => app(UpdateConversation::class)->take($this->chat(), $this->owner->id));
    expect(($this->fresh)($q)->outcome)->toBe('team');
    FakeAiGateway::install()->reply('Sí quedan de talla 38 en la sede norte.');
    ($this->in)(fn () => app(UpdateConversation::class)->aiMode($this->chat(), 'auto', $this->owner->id));
    expect(last($this->received()))->toBe('Sí quedan de talla 38 en la sede norte.')->and(($this->fresh)($q)->outcome)->toBe('told');
});

it('que lo recuerde: quien administra la guarda de una vez y un asesor la deja propuesta', function () {
    $q = ($this->asked)('¿Reciben mascotas en el local?', reusable: true);
    FakeAiGateway::install()->reply('Sí, las mascotas son bienvenidas.');
    $this->answer($q, ['answer' => 'Sí, son bienvenidas', 'remember' => true])->assertOk();
    $faq = ($this->in)(fn () => KnowledgeSource::query()->where('kind', 'faq')->sole());
    expect($faq->question)->toBe('¿Reciben mascotas en el local?')->and($faq->body)->toBe('Sí, son bienvenidas')->and(($this->fresh)($q)->learned)->toBe('saved');

    $q = ($this->asked)('¿La sede sur tiene parqueadero?', reusable: true);
    $pedro = $this->teammate();
    $this->giveChatTo($pedro);
    FakeAiGateway::install()->reply('Sí, tiene 20 puestos.');
    $this->answer($q, ['answer' => 'Sí, 20 puestos', 'remember' => true], $pedro)->assertOk();
    $proposed = ($this->in)(fn () => AgentQuestion::query()->sole());
    expect($proposed->question)->toBe('¿La sede sur tiene parqueadero?')->and($proposed->proposed_answer)->toBe('Sí, 20 puestos')->and($proposed->status)->toBe('pending')
        ->and(($this->fresh)($q)->learned)->toBe('proposed')->and(($this->in)(fn () => KnowledgeSource::query()->count()))->toBe(1);

    // Sin la casilla no se aprende nada.
    $q = ($this->asked)('¿Hay talla 40 en la sede norte?');
    FakeAiGateway::install()->reply('No quedan de la talla 40.');
    $this->answer($q, 'No quedan')->assertOk();
    expect(($this->fresh)($q)->learned)->toBeNull()->and(($this->in)(fn () => AgentQuestion::query()->count()))->toBe(1);
});

it('lo de otra persona no se guarda para todos: con su nombre queda propuesto y con su teléfono, nada', function () {
    $q = ($this->asked)('¿Ana puede pasar hoy por su pedido?', reusable: true);
    FakeAiGateway::install()->reply('Sí, puedes pasar hoy por tu pedido.');
    $this->answer($q, ['answer' => 'Sí, que pase hoy', 'remember' => true])->assertOk();
    expect(($this->fresh)($q)->learned)->toBe('proposed')->and(($this->in)(fn () => KnowledgeSource::query()->count()))->toBe(0);
    $q = ($this->asked)('¿A qué número llaman para garantías?', reusable: true);
    FakeAiGateway::install()->reply('Ya te comparto con quién hablar de tu garantía: 3001112233.');
    $this->answer($q, ['answer' => 'Al 3001112233 de garantías', 'remember' => true])->assertOk();
    expect(($this->fresh)($q)->learned)->toBeNull();
});
