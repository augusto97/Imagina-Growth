<?php

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Actions\ExpireTeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agent\Support\EchoRunner;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;

/*
 * «Le pregunta a tu equipo» antes de hacer algo (0.90.0, docs/diseno/conexiones-abiertas.md §5): alguien lo ve con sus datos y toca
 * «Hacerlo», «Cambiar algo» o «No». Se hace lo que se vio, una sola vez, y el cliente se entera de cómo quedó.
 */
uses(TeamApprovalFixtures::class);

beforeEach(function () {
    $this->setUpTeamApprovals();
    $this->online = fn (User $user) => app(InboxPresence::class)->heartbeat($this->ws->id, $user->id, true);
});

it('pide permiso con los datos a la vista, no hace nada todavía y el cliente lee que lo confirman', function () {
    $this->teamAction();
    $q = $this->wants();

    expect($this->erp)->toBe([])->and($this->runs())->toBe([])
        ->and(last($this->received()))->toBe('Déjame confirmar ese cupo con el equipo y te cuento por aquí.')
        ->and($q->isApproval())->toBeTrue()->and($q->status)->toBe('pending')->and($q->question)->toBe('Reservar un cupo. Día: viernes, Personas: 2')
        ->and($q->proposal['values'])->toBe(['dia' => 'viernes', 'personas' => 2])->and($q->proposal['system'])->toBe('erp.test')
        ->and($this->told())->toContain('todavía no se ha hecho');
    // Los datos van cifrados y la historia lleva solo el id.
    $row = DB::table('ai_team_questions')->where('id', $q->id)->first();
    expect((string) $row->proposal)->not->toContain('viernes')->and((string) $row->question)->not->toContain('viernes');
    $event = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'team_question')->sole());
    expect($event->data)->toBe(['question' => $q->publicId()]);
});

it('el aviso dice qué quiere hacer, abre la tarjeta y se puede tapar en la pantalla bloqueada', function () {
    $this->teamAction();
    $q = $this->wants();
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'agent.question')->sole());
    expect($notice->title)->toBe('La IA pide permiso en el chat de Ana')->and($notice->body)->toBe('Reservar un cupo. Día: viernes, Personas: 2')
        ->and($notice->url)->toEndWith("/bandeja/{$this->chat()->publicId()}?accion=contestar");
    $push = collect($this->push->sent)->firstWhere('title', 'La IA pide permiso en el chat de Ana');
    expect($push['actions'])->toContain(['action' => 'answer', 'title' => 'Revisar'])->and($push['body'])->toBe('Reservar un cupo. Día: viernes, Personas: 2')->and($push['tag'])->toBe('pregunta-'.$this->chat()->publicId());
    // Quien apagó «Mostrar el mensaje en el aviso» no ve los datos del cliente con el teléfono bloqueado.
    $this->actingAs($this->owner)->putJson("{$this->api}/notices/preferences", ['settings' => ['conversations' => ['preview' => false]]])->assertOk();
    $this->push->sent = [];
    $this->wants(['dia' => 'sábado', 'personas' => 2], 'Mejor el sábado');
    $push = collect($this->push->sent)->firstWhere('title', 'La IA pide permiso en el chat de Ana');
    expect($push)->not->toBeNull()->and(json_encode($push, JSON_UNESCAPED_UNICODE))->not->toContain('sábado');
});

it('«Hacerlo» hace exactamente lo que se vio, una vez, y la IA le cuenta al cliente cómo quedó', function () {
    $action = $this->teamAction();
    $q = $this->wants();
    $ai = FakeAiGateway::install()->reply('¡Listo! Tu cupo del viernes quedó reservado.');
    $r = $this->allow($q)->assertOk();

    $run = $this->runs()[0];
    expect($this->erp)->toBe([['dia' => 'viernes', 'personas' => 2, 'key' => $run->id]])->and($this->runs())->toHaveCount(1)
        ->and($run->status)->toBe('succeeded')->and($run->decided_by)->toBe($this->owner->id)->and($run->input)->toBe(['dia' => 'viernes', 'personas' => 2])
        ->and($run->output)->toBe(['Reserva' => 'R-15'])
        ->and(last($this->received()))->toBe('¡Listo! Tu cupo del viernes quedó reservado.')->and($r->json('ai_questions'))->toBe([]);
    $q = $this->fresh($q);
    expect($q->status)->toBe('answered')->and($q->outcome)->toBe('told')->and($q->decision())->toBe('allowed')->and($q->answer)->toBe("Listo, quedó hecho.\nReserva: R-15")
        ->and($q->run_id)->toBe($run->id)->and($action->refresh()->uses_count)->toBe(1);
    // La IA recibe qué se hizo y cómo quedó, no los datos para escribirlos otra vez.
    expect(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('lo autorizó y ya se hizo')->toContain('R-15');
    // En la historia queda quién lo autorizó y en la actividad del negocio también, sin los datos.
    $event = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'team_answered')->sole());
    $log = DB::table('audit_logs')->where('action', 'agent.approval_allowed')->sole();
    expect($event->actor)->toBe($this->owner->id)->and($log->user_id)->toBe($this->owner->id)->and((string) $log->changes)->not->toContain('viernes');
});

it('dos personas a la vez: se hace una vez y la segunda lo lee así', function () {
    $this->teamAction();
    $q = $this->wants();
    $pedro = $this->teammate();
    $this->giveChatTo($pedro);
    // Pedro toca «Hacerlo» mientras el sistema todavía está contestando lo que autorizó la dueña.
    $second = null;
    $this->erpSays = function () use ($q, $pedro, &$second) {
        $second ??= $this->allow($q, [], $pedro);

        return Http::response(['reserva' => 'R-15'], 201);
    };
    FakeAiGateway::install()->reply('¡Listo! Tu cupo del viernes quedó reservado.');
    $this->allow($q)->assertOk();
    expect($this->erp)->toHaveCount(1)->and($this->runs())->toHaveCount(1);
    $second->assertStatus(409)->assertJsonPath('error', 'resolved')->assertJsonPath('message', "{$this->owner->name} ya lo autorizó y se está haciendo.");

    $this->allow($q, [], $pedro)->assertStatus(409)->assertJsonPath('message', "{$this->owner->name} ya lo autorizó y quedó hecho.");
    $this->deny($q, 'No hay cupos', $pedro)->assertStatus(409)->assertJsonPath('message', "{$this->owner->name} ya lo autorizó y quedó hecho.");
    // Dos toques de la misma persona son uno.
    $this->allow($q)->assertOk();
    expect($this->erp)->toHaveCount(1)->and($this->runs())->toHaveCount(1);
});

it('si el cliente escribió después, «Hacerlo» lo muestra antes; al tocarlo ya leído, se hace', function () {
    $this->teamAction();
    $q = $this->wants();
    $this->travel(1)->minutes();
    $wrote = $this->arrives('Mejor no, déjalo para la otra semana');
    $r = $this->allow($q)->assertStatus(409)->assertJsonPath('error', 'wrote')->assertJsonPath('seen', $wrote->publicId());
    expect($r->json('message'))->toBe('El cliente escribió después: «Mejor no, déjalo para la otra semana». Léelo antes de hacerlo.')->and($this->erp)->toBe([])->and($this->fresh($q)->status)->toBe('pending');
    // La tarjeta lo trae.
    $card = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->assertOk()->json('ai_questions.0');
    expect($card['kind'])->toBe('approval')->and($card['approval']['wrote'])->toMatchArray(['id' => $wrote->publicId(), 'text' => 'Mejor no, déjalo para la otra semana']);

    FakeAiGateway::install()->reply('Tu cupo del viernes quedó reservado.');
    $this->allow($q, ['seen' => $wrote->publicId()])->assertOk();
    expect($this->erp)->toHaveCount(1);
});

it('«Cambiar algo» pasa por las reglas de la acción y deja el antes y el después', function () {
    $this->teamAction();
    $q = $this->wants();
    // Un dato que no vale dice cuál y qué pasa; no se hace nada.
    $this->allow($q, ['changes' => ['personas' => 'muchas']])->assertStatus(422)->assertJsonPath('error', 'invalid')->assertJsonPath('field', 'personas');
    $this->allow($q, ['changes' => ['dia' => '']])->assertStatus(422)->assertJsonPath('field', 'dia');
    $this->allow($q, ['changes' => ['otra' => 'x']])->assertStatus(422)->assertJsonPath('message', 'Ese dato no se puede cambiar aquí.');
    expect($this->erp)->toBe([])->and($this->fresh($q)->status)->toBe('pending')->and($this->runs())->toBe([]);

    $ai = FakeAiGateway::install()->reply('Te reservamos el sábado porque el viernes ya no hay cupo.');
    $this->allow($q, ['changes' => ['dia' => 'sábado']])->assertOk();
    expect($this->erp[0])->toMatchArray(['dia' => 'sábado', 'personas' => 2]);
    $q = $this->fresh($q);
    expect($q->proposal['changed'])->toBe([['key' => 'dia', 'label' => 'Día', 'from' => 'viernes', 'to' => 'sábado']])->and($q->question)->toBe('Reservar un cupo. Día: viernes, Personas: 2')
        ->and($q->subject())->toBe('Reservar un cupo. Día: sábado, Personas: 2')
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Día: antes «viernes», ahora «sábado»');
    // La historia del chat también lo dice.
    $line = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->json('events'))->firstWhere('kind', 'team_answered');
    expect($line['data'])->toMatchArray(['kind' => 'approval', 'decision' => 'allowed', 'changes' => 'Día: antes «viernes», ahora «sábado»', 'question' => 'Reservar un cupo. Día: viernes, Personas: 2']);
});

it('«No», con motivo o sin él: no se hace y la IA lo dice con sus palabras', function () {
    $this->teamAction();
    $q = $this->wants();
    $ai = FakeAiGateway::install()->reply('Por ahora no podemos reservar el viernes: tenemos un evento privado. ¿Te sirve otro día?');
    $this->deny($q, 'El viernes hay un evento privado')->assertOk();
    $q = $this->fresh($q);
    expect($this->erp)->toBe([])->and($q->decision())->toBe('denied')->and($q->outcome)->toBe('told')->and($q->answer)->toBe('No: El viernes hay un evento privado')
        ->and($this->runs()[0]->status)->toBe('declined')->and($this->runs()[0]->decided_by)->toBe($this->owner->id)
        ->and(last($this->received()))->toContain('evento privado')
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('El viernes hay un evento privado')->toContain('no se hizo');

    // Sin motivo: no lo inventa.
    $q = $this->wants(['dia' => 'domingo', 'personas' => 2], 'Entonces el domingo');
    $ai = FakeAiGateway::install()->reply('El domingo no se puede. ¿Miramos otro día?');
    $this->deny($q)->assertOk();
    expect($this->fresh($q)->answer)->toBe('No')->and($this->fresh($q)->outcome)->toBe('told')->and(last($this->received()))->toBe('El domingo no se puede. ¿Miramos otro día?')
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('sin inventar uno');
});

it('lo que ya no se puede hacer lo dice y no falla', function (Closure $change, string $why) {
    $action = $this->teamAction();
    $q = $this->wants();
    ($this->in)(fn () => $change($action));
    $r = $this->allow($q)->assertStatus(409)->assertJsonPath('error', 'cannot');
    expect($r->json('message'))->toContain($why)->and($this->erp)->toBe([])->and($this->fresh($q)->status)->toBe('pending');
    // La tarjeta ya lo dice sin tocar nada, y todavía se le puede decir que no.
    expect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->json('ai_questions.0.approval.cannot'))->toContain($why);
    FakeAiGateway::install()->reply('Ese cupo no se puede reservar.');
    $this->deny($q)->assertOk();
    expect($this->fresh($q)->decision())->toBe('denied');
})->with([
    'la borraron' => [fn ($a) => $a->delete(), 'ya no existe'],
    'la apagaron' => [fn ($a) => $a->forceFill(['status' => 'paused'])->save(), 'está apagada'],
    'la cambiaron' => [fn ($a) => $a->forceFill(['version_hash' => 'v2'])->save(), 'Cambiaron la acción'],
]);

it('un chat cerrado, tomado o con la IA apagada: no se hace nada y quien llega tarde lo lee', function (string $how, string $status, string $message) {
    $this->teamAction();
    $q = $this->wants();
    $chat = $this->chat();
    match ($how) {
        'cerrar' => $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$chat->publicId()}", ['status' => 'closed'])->assertOk(),
        'tomar' => $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/take")->assertOk(),
        'apagar' => ($this->in)(fn () => app(UpdateConversation::class)->aiMode($chat, 'off', $this->owner->id)),
    };
    expect($this->fresh($q)->status)->toBe($status);
    $this->allow($q)->assertStatus(409)->assertJsonPath('error', 'resolved')->assertJsonPath('message', $message);
    expect($this->erp)->toBe([])->and($this->runs())->toBe([]);
})->with([
    'cerrado' => ['cerrar', 'canceled', 'Ya no hace falta: el chat se cerró, apagaron la IA ahí o el cliente cambió de idea. No se hizo nada.'],
    'tomado' => ['tomar', 'taken', 'Alguien del equipo ya se encargó del chat y no se hizo nada. Si hace falta, hazlo tú.'],
    'IA apagada' => ['apagar', 'canceled', 'Ya no hace falta: el chat se cerró, apagaron la IA ahí o el cliente cambió de idea. No se hizo nada.'],
]);

it('si el sistema dice que no, no cambió nada: la petición sigue esperando y se puede intentar otra vez', function () {
    $this->teamAction();
    $q = $this->wants();
    $this->erpSays = fn () => Http::response(['error' => 'lleno'], 422);
    $r = $this->allow($q, ['changes' => ['dia' => 'sábado']])->assertStatus(409)->assertJsonPath('error', 'failed');
    expect($r->json('message'))->toStartWith('No se hizo: ');
    $fresh = $this->fresh($q);
    // Espera otra vez con los datos que pidió la IA y con lo que pasó.
    expect($fresh->status)->toBe('pending')->and($fresh->outcome)->toBeNull()->and($fresh->answered_by)->toBeNull()->and($fresh->proposal['values']['dia'])->toBe('viernes')
        ->and($fresh->decision())->toBeNull()->and($this->runs()[0]->status)->toBe('failed')->and($this->received())->toHaveCount(1);
    $card = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->json('ai_questions.0');
    expect($card['state'])->toBe('asks')->and($card['approval']['problem'])->not->toBeNull();

    $this->erpSays = null;
    FakeAiGateway::install()->reply('Tu cupo del viernes quedó reservado.');
    $this->allow($q)->assertOk();
    expect($this->erp)->toHaveCount(2)->and($this->runs())->toHaveCount(2)->and($this->fresh($q)->outcome)->toBe('told');
});

it('si no se sabe si quedó hecho, no se repite: el cliente se entera y el chat pasa a quien lo autorizó', function (Closure $says) {
    $this->teamAction();
    $q = $this->wants();
    ($this->online)($this->owner);
    $this->erpSays = $says;
    $r = $this->allow($q)->assertStatus(409)->assertJsonPath('error', 'unsure');
    expect($r->json('message'))->toContain('erp.test')->and($this->erp)->toHaveCount(1);
    $q = $this->fresh($q);
    $chat = $this->chat();
    expect($q->status)->toBe('answered')->and($q->outcome)->toBe('closed')->and($chat->ai_hold)->toBe('handoff')->and($chat->handoff_reason)->toBe('action_failed')
        ->and($chat->assignee_id)->toBe($this->owner->id)->and($chat->handoff_summary)->toContain('Reservar un cupo')
        ->and(last($this->received()))->toBe('No pude comprobar si quedó hecho; una persona del equipo lo revisa y te escribe.');
    $pedro = $this->teammate();
    $this->giveChatTo($pedro);
    $this->allow($q, [], $pedro)->assertStatus(409)->assertJsonPath('message', "{$this->owner->name} ya lo autorizó y no supimos si quedó hecho: hay que revisarlo antes de repetirlo.");
    expect($this->erp)->toHaveCount(1);
})->with([
    'se cayó' => [fn () => Http::response('no', 503)],
    'se cortó' => [fn () => throw new ConnectionException('timeout')],
]);

it('si el proceso se corta mientras se hace, no se repite y lo revisa una persona', function () {
    $this->teamAction();
    $q = $this->wants();
    // Queda escrito que se autorizó y que se estaba haciendo; nunca llegó el resultado.
    ($this->in)(function () use ($q) {
        $run = AgentActionRun::query()->create(['workspace_id' => $this->ws->id, 'action_id' => $q->proposal['action'], 'action_key' => 'reservar', 'action_name' => 'Reservar un cupo', 'kind' => 'write',
            'conversation_id' => $q->conversation_id, 'contact_id' => $q->contact_id, 'status' => 'confirmed', 'input' => ['dia' => 'viernes'], 'decided_by' => $this->owner->id, 'confirmed_at' => now(), 'is_test' => false]);
        $q->forceFill(['status' => 'answered', 'outcome' => 'doing', 'answered_by' => $this->owner->id, 'answered_at' => now(), 'run_id' => $run->id, 'proposal' => ['decision' => 'allowed'] + $q->proposal])->save();
    });
    $card = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->json('ai_questions.0');
    expect($card['state'])->toBe('doing');
    $this->travel(20)->minutes();
    ($this->online)($this->owner);
    $this->artisan('igr:agent:actions-expire')->assertSuccessful();
    $q = $this->fresh($q);
    expect($q->outcome)->toBe('closed')->and($this->runs()[0]->status)->toBe('failed')->and($this->erp)->toBe([])
        ->and($this->chat()->handoff_reason)->toBe('action_failed')->and($this->chat()->assignee_id)->toBe($this->owner->id)
        ->and(last($this->received()))->toBe('No pude comprobar si quedó hecho; una persona del equipo lo revisa y te escribe.');
});

it('si nadie decide a tiempo, el chat pasa a una persona y no se hace nada', function () {
    $this->teamAction();
    $q = $this->wants();
    $this->travelTo($q->due_at->addMinute());
    ($this->in)(fn () => app(ExpireTeamQuestion::class)->handle($this->fresh($q)));
    $chat = $this->chat();
    expect($this->fresh($q)->status)->toBe('expired')->and($chat->handoff_reason)->toBe('no_team_answer')
        ->and($chat->handoff_summary)->toBe('No se hizo y falta decidirlo: «Reservar un cupo. Día: viernes, Personas: 2»')
        ->and(last($this->received()))->toBe('Todavía no me lo confirman. Le pasé tu conversación a una persona del equipo para que lo revise contigo.');
    $this->allow($q)->assertStatus(409)->assertJsonPath('message', 'Nadie respondió a tiempo y el chat pasó a una persona. No se hizo nada.');
    expect($this->erp)->toBe([]);
});

it('un asesor decide en los chats que ve; en los demás, no existe', function () {
    $this->teamAction();
    $q = $this->wants();
    $pedro = $this->teammate();
    ($this->in)(fn () => Conversation::query()->whereKey($this->chat()->id)->update(['assignee_id' => $this->owner->id]));
    $this->allow($q, [], $pedro)->assertNotFound();
    $this->deny($q, null, $pedro)->assertNotFound();
    $this->allow($q, [], $this->teammate(WorkspaceRole::Viewer, 'Lucía'))->assertForbidden();
    expect($this->erp)->toBe([]);
    // Una respuesta escrita no autoriza nada, y una pregunta no se autoriza.
    $this->answer($q, 'Dale')->assertNotFound();
    $this->giveChatTo($pedro);
    FakeAiGateway::install()->reply('Tu cupo del viernes quedó reservado.');
    $this->allow($q, [], $pedro)->assertOk();
    expect($this->runs()[0]->decided_by)->toBe($pedro->id);
});

it('a quien solo nombraron con «@» le deja contestar un dato, no autorizar', function () {
    $this->teamAction();
    $q = $this->wants();
    $pedro = $this->teammate();
    ($this->in)(fn () => Conversation::query()->whereKey($this->chat()->id)->update(['assignee_id' => $this->owner->id]));
    $pedro->forceFill(['name' => 'Pedro Ruiz'])->save();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/notes", ['body' => '@Pedro Ruiz ¿tenemos cupo?'])->assertCreated();
    $this->allow($q, [], $pedro)->assertForbidden();
    $this->deny($q, null, $pedro)->assertForbidden();
    expect($this->erp)->toBe([])->and($this->fresh($q)->status)->toBe('pending');

    $asked = ($this->in)(fn () => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $q->conversation_id, 'contact_id' => $q->contact_id, 'question' => '¿Hay parqueadero?',
        'reusable' => false, 'status' => 'pending', 'due_at' => now()->addMinutes(20)]));
    FakeAiGateway::install()->reply('Sí, hay parqueadero.');
    $this->answer($asked, 'Sí, para 10 carros', as: $pedro)->assertOk();
    expect($this->fresh($asked)->answered_by)->toBe($pedro->id);
});

it('en el tope de una hora también cuenta lo que el agente ya sabía hacer', function () {
    config(['igr-ai.actions.per_conversation_hour' => 2]);
    $this->teamAction(['permission' => 'alone']);
    FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    $this->says('Hola');
    ($this->in)(function () {
        foreach (['own:coupon', 'own:charge'] as $key) {
            AgentActionRun::query()->create(['workspace_id' => $this->ws->id, 'action_id' => null, 'action_key' => $key, 'action_name' => 'x', 'kind' => 'write', 'conversation_id' => $this->chat()->id,
                'contact_id' => $this->contact->id, 'status' => 'succeeded', 'input' => [], 'is_test' => false]);
        }
    });
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes', 'personas' => 2])->reply('Te paso con una persona.');
    $this->says('Quiero un cupo para el viernes');
    expect($this->erp)->toBe([])->and($this->told())->toContain('Ya usaste muchas acciones en esta conversación');
});

it('cuenta una sola vez en «Por atender», con su marca', function () {
    $this->teamAction();
    $this->wants();
    $badge = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/badge")->assertOk();
    expect($badge->json('waiting'))->toBe(1)->and($badge->json('questions'))->toBe(1);
    $row = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?ai_question=1")->assertOk()->json('data.0');
    expect($row['ai_question'])->toMatchArray(['state' => 'asks', 'count' => 1, 'kind' => 'approval']);
    $peek = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/peek")->assertOk();
    expect($peek->json('question'))->toBe('Reservar un cupo. Día: viernes, Personas: 2')->and($peek->json('question_kind'))->toBe('approval');
});

it('pedir lo mismo otra vez no abre otra petición y cambiar un dato la reemplaza', function () {
    $this->teamAction();
    $first = $this->wants();
    // Insiste: la IA lo vuelve a pedir igual.
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes', 'personas' => 2])->reply('Sigo esperando la confirmación del equipo sobre tu cupo.');
    $this->says('¿Y qué pasó con mi cupo?');
    expect(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(1)->and($this->told())->toContain('no lo pidas otra vez');
    // Cambió de día.
    $second = $this->wants(['dia' => 'sábado', 'personas' => 2], 'Mejor el sábado');
    expect($this->fresh($first)->status)->toBe('canceled')->and($second->status)->toBe('pending')->and($second->question)->toContain('sábado')
        ->and(($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->count()))->toBe(1);
    $this->allow($first)->assertStatus(409)->assertJsonPath('error', 'resolved');
    expect($this->erp)->toBe([]);
});

it('lo que ya le dijeron que no igual no se vuelve a pedir ese día', function () {
    $this->teamAction();
    $q = $this->wants();
    FakeAiGateway::install()->reply('El viernes no se puede.');
    $this->deny($q, 'Está lleno')->assertOk();
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes', 'personas' => 2])->reply('El viernes está lleno. ¿Te sirve otro día?');
    $this->says('Porfa, el viernes');
    expect(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(1)->and($this->told())->toContain('ya dijo que no');
});

it('si el cliente ya no lo quiere, la IA lo retira y nadie tiene que decidir', function () {
    $this->teamAction();
    $q = $this->wants();
    $ai = FakeAiGateway::install()->callTool('withdraw_request', ['request' => 'reservar'])->reply('Listo, no reservamos nada. Aquí estoy si lo necesitas.');
    $this->says('Ya no, gracias');
    expect($ai->requests[0]['tools'])->toContain('withdraw_request')
        ->and($this->fresh($q)->status)->toBe('canceled')->and($this->actingAs($this->owner)->getJson("{$this->api}/inbox/badge")->json('waiting'))->toBe(0);
    $kinds = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->json('events'))->pluck('kind')->all();
    expect($kinds)->toContain('team_question_withdrawn');
    // Sin nada esperando, la herramienta no está.
    $ai = FakeAiGateway::install()->reply('¡Hola!');
    $this->says('Hola');
    expect($ai->requests[0]['tools'])->not->toContain('withdraw_request');
});

it('mientras espera sigue atendiendo, sin decir que ya quedó', function () {
    $this->teamAction();
    $this->wants();
    $ai = FakeAiGateway::install()->reply('Abrimos de 8 a 5. Tu cupo todavía lo estoy confirmando con el equipo.');
    $this->says('¿A qué hora abren?');
    $sent = json_encode([$ai->requests[0]['request']->system, $ai->requests[0]['request']->messages], JSON_UNESCAPED_UNICODE);
    expect($sent)->toContain('Le pediste permiso al equipo para hacer esto')->toContain('Reservar un cupo. Día: viernes');
});

it('si la IA no puede decirlo, queda listo para que lo envíe una persona', function () {
    $this->teamAction();
    $q = $this->wants();
    FakeAiGateway::install()->reply('')->reply('')->reply('');
    $this->allow($q)->assertOk();
    $q = $this->fresh($q);
    expect($this->erp)->toHaveCount(1)->and($q->outcome)->toBe('team')->and($this->chat()->handoff_reason)->toBe('answer_not_sent')->and($this->chat()->handoff_summary)->toContain('R-15');
    $card = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->json('ai_questions.0');
    expect($card['state'])->toBe('ready')->and($card['approval']['decision'])->toBe('allowed')->and($card['answer'])->toContain('R-15');
});

it('en una sugerencia y en «Pruébalo» no se le pide permiso a nadie: se ve qué pediría', function () {
    $this->teamAction();
    $this->says('Hola');
    ($this->in)(fn () => Conversation::query()->whereKey($this->chat()->id)->update(['ai_mode' => 'assist']));
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Lo confirmo con el equipo y te cuento.');
    $this->says('Quiero un cupo el viernes');
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->assertOk();
    expect($detail->json('ai_suggestion.wants'))->toBe(['Reservar un cupo. Día: viernes'])->and($detail->json('ai_suggestion.asks'))->toBe([])
        ->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0)->and($this->erp)->toBe([]);

    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'sábado'])->reply('Lo confirmo con el equipo y te cuento.');
    $test = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Quiero un cupo el sábado']]])->assertOk();
    expect($test->json('validation.ask_team.0'))->toMatchArray(['question' => 'Reservar un cupo. Día: sábado', 'kind' => 'approval'])->and($this->erp)->toBe([])
        ->and($this->runs()[0]->is_test)->toBeTrue()->and($this->runs())->toHaveCount(1);
});

it('con «Te pasa el chat» cuando no sabe algo, igual pide permiso y las instrucciones no cambian', function () {
    ($this->in)(fn () => DB::table('ai_agent_settings')->where('workspace_id', $this->ws->id)->update(['handoff_rules' => json_encode(['unknown_answer' => 'handoff'] + AgentSettings::defaultHandoff())]));
    $this->teamAction();
    $q = $this->wants();
    $ai = FakeAiGateway::install()->reply('Tu cupo del viernes quedó reservado.');
    $this->allow($q)->assertOk();
    expect($this->fresh($q)->outcome)->toBe('told')->and($ai->requests[0]['tools'])->not->toContain('ask_team');
});

it('con dos cosas esperando, lo tercero lo atiende una persona', function () {
    $this->teamAction();
    $this->teamAction(['key' => 'evento', 'name' => 'Separar un evento']);
    $this->teamAction(['key' => 'mesa', 'name' => 'Separar una mesa']);
    $this->wants();
    FakeAiGateway::install()->callTool('action_evento', ['dia' => 'viernes'])->reply('También lo confirmo con el equipo y te cuento.');
    $this->says('Y separa un evento');
    FakeAiGateway::install()->callTool('action_mesa', ['dia' => 'viernes'])->reply('Alguien del equipo sigue con eso.');
    $this->says('Y una mesa');
    $chat = $this->chat();
    expect($chat->handoff_reason)->toBe('needs_person')->and($chat->handoff_summary)->toContain('Separar una mesa')->and($this->erp)->toBe([]);
});

it('una acción que solo consulta también puede pedir permiso, y si falla se puede repetir', function () {
    $echo = EchoRunner::install();
    $this->teamAction(['type' => 'mcp', 'kind' => 'read', 'request' => []]);
    $q = $this->wants();
    $echo->next = ActionOutcome::failed('timeout', 10);
    $this->allow($q)->assertStatus(409)->assertJsonPath('error', 'failed');
    expect($this->fresh($q)->status)->toBe('pending');
    $echo->next = null;
    FakeAiGateway::install()->reply('Tu radicado es R-2.');
    $this->allow($q)->assertOk();
    expect($echo->calls)->toHaveCount(2)->and($echo->calls[1]->runId)->toBe($this->runs()[1]->id)->and($this->fresh($q)->answer)->toBe('Radicado: R-2');
});

it('el turno que se corrige no deja dos peticiones, y un turno que no sale no deja ninguna', function () {
    $this->teamAction();
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Tu cupo cuesta $90.000.')->callTool('action_reservar', ['dia' => 'viernes'])->reply('Lo confirmo con el equipo y te cuento por aquí.');
    $this->says('Quiero un cupo el viernes');
    expect(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(1)->and(last($this->received()))->toBe('Lo confirmo con el equipo y te cuento por aquí.');
});

it('la respuesta que solo habla de otra cosa se corrige para que el cliente sepa que lo confirman', function () {
    $this->teamAction();
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Claro que sí, con gusto.');
    $this->says('Quiero un cupo el viernes');
    expect(last($this->received()))->toBe('Claro que sí, con gusto. Lo confirmo con el equipo y te cuento por aquí.');
});

it('si el proceso que se lo cuenta se cae después de enviar, no lo repite', function () {
    $this->teamAction();
    $q = $this->wants();
    Queue::fake([TellTeamAnswer::class]);
    $this->allow($q)->assertOk();
    Queue::assertPushed(TellTeamAnswer::class, 1);
    expect($this->fresh($q)->outcome)->toBeNull()->and($this->received())->toHaveCount(1);
    FakeAiGateway::install()->reply('Tu cupo del viernes quedó reservado.');
    $this->tellAgain($q);
    $this->tellAgain($q);
    expect($this->received())->toHaveCount(2)->and($this->fresh($q)->outcome)->toBe('told')->and(($this->in)(fn () => AgentTurn::query()->where('status', 'replied')->count()))->toBe(2);
});
