<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Jobs\SendChatRating;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * Lo que una automatización le puede hacer a un chat (0.93.0): cerrarlo, dejarlo en espera hasta un día, ponerle o quitarle etiquetas,
 * dejar una nota, prender o pausar la IA y pasarlo a un equipo. Por las mismas puertas que a mano. Lo que se cuida: no le quita el chat a
 * quien lo está atendiendo, no cierra ni pospone a un cliente que acaba de escribir, y la historia dice qué automatización lo hizo.
 */

beforeEach(fn () => $this->waitingWorld());

/** Una automatización que empieza cuando nadie contesta en media hora y hace esto. */
function chatStepsWhenLate(object $test, array ...$nodes)
{
    return $test->waitingFlow($test->watchOf('chat_unanswered', 30, 'minutes'), $nodes, ['name' => 'Nadie contesta']);
}

function chatStep(string $type, array $config = [], string $id = 'do'): array
{
    return ['id' => $id, 'type' => $type, 'config' => $config];
}

it('cierra el chat con cómo terminó, sin preguntar «¿Cómo te atendimos?», y la historia dice cuál automatización fue', function () {
    $flow = $this->waitingFlow($this->watchOf('customer_silent', 1, 'days'), [chatStep('chat_close', ['outcome' => 'no_reply']), self::waitStep(1, 'hours'), chatStep('chat_label', ['add' => ['Volver a escribirle']], 'l')], ['name' => 'Clientes callados']);
    $chat = $this->chatOf();
    $this->later(1455);

    $chat = $this->inside(fn () => $chat->refresh());
    expect($chat->status)->toBe('closed')->and($chat->outcome)->toBe('no_reply')->and($chat->outcome_by)->toBe('flow');
    $line = $this->history($chat, 'status')[0];
    expect($line->actor)->toBe('flow')->and($line->data['flow'])->toBe($flow->publicId())->and($line->data['survey'])->toBeFalse()
        ->and($this->steps($this->runs()[0])['do']->outcome)->toBe('continue');

    // Lo que ella misma hizo no la corta: una hora después sigue.
    $this->later(61);
    expect($this->inside(fn () => $chat->refresh())->labels)->toBe(['Volver a escribirle'])->and($this->runs()[0]->status)->toBe('completed');

    $events = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}")->assertOk()->json('events');
    expect(collect($events)->firstWhere('kind', 'status'))->toMatchArray(['actor' => ['kind' => 'user', 'name' => 'La automatización «Clientes callados»', 'flow' => $flow->publicId()]])
        ->and(collect($events)->firstWhere('kind', 'label')['data']['labels'])->toBe('Volver a escribirle');
});

it('una automatización que no empezó por un chat quieto sí pregunta cómo lo atendieron', function () {
    Queue::fake([SendChatRating::class]);
    $this->ws->forceFill(['settings' => ['inbox' => ['service' => ['rating' => ['enabled' => true]]]] + (array) $this->ws->settings])->save();
    $chat = $this->chatOf();
    $this->inside(fn () => ConversationEvent::record($this->ws->id, $chat->id, 'message', 'ai', ['message' => 'msg_x']));
    $this->waitingFlow(['type' => 'event', 'event' => 'order.paid', 'filters' => []], [chatStep('chat_close', ['outcome' => 'sold'])]);
    $this->flowEvent('order.paid', ['order' => ['order_id' => '77', 'number' => '77', 'total' => '50000.00', 'currency' => 'COP', 'status' => 'processing']], $this->contact);
    $this->flowTick();
    expect($this->inside(fn () => $chat->refresh())->status)->toBe('closed');
    Queue::assertPushed(SendChatRating::class);
});

it('no cierra ni pospone a quien acaba de escribir, y lo dice', function (string $type, array $config) {
    // La automatización empezó por un pago: mientras esperaba, el cliente preguntó algo.
    $this->waitingFlow(['type' => 'event', 'event' => 'order.paid', 'filters' => []], [self::waitStep(1, 'hours'), chatStep($type, $config)]);
    $chat = $this->chatOf();
    $this->flowEvent('order.paid', ['order' => ['order_id' => '77', 'number' => '77', 'total' => '50000.00', 'currency' => 'COP', 'status' => 'processing']], $this->contact);
    $this->flowTick();
    $this->travel(30)->minutes();
    $this->chat($chat, ['awaiting_since' => now(), 'last_inbound_at' => now()]);
    $this->later(31);
    $step = $this->steps($this->runs()[0])['do'];
    expect($this->inside(fn () => $chat->refresh())->status)->toBe('open')->and($step->outcome)->toBe('skipped')->and($step->details['reason'])->toBe('client_waiting');
})->with(['cerrar' => ['chat_close', []], 'dejar en espera' => ['chat_pending', ['mode' => 'for', 'duration' => ['value' => 3, 'unit' => 'hours']]]]);

it('deja el chat en espera hasta un día y a esa hora vuelve', function (array $config, string $back) {
    $ana = $this->seller('Ana');
    chatStepsWhenLate($this, chatStep('chat_pending', $config));
    $chat = $this->waitingChat(0, ['assignee_id' => $ana->id]);
    $this->later(31);
    $chat = $this->inside(fn () => $chat->refresh());
    $reminder = $this->inside(fn () => InboxReminder::query()->sole());
    expect($chat->status)->toBe('pending')->and($chat->pending_since)->not->toBeNull()
        ->and($reminder->snooze)->toBeTrue()->and($reminder->user_id)->toBe($ana->id)
        ->and($reminder->remind_at->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe($back)
        ->and($this->history($chat, 'status')[0]->actor)->toBe('flow')->and($this->history($chat, 'status')[0]->data['until'])->not->toBeEmpty();
})->with([
    'tres horas' => [['mode' => 'for', 'duration' => ['value' => 3, 'unit' => 'hours']], '2026-11-18 13:31'],
    'mañana a las 9' => [['mode' => 'tomorrow'], '2026-11-19 09:00'],
]);

it('sin nadie a cargo, el chat que vuelve le avisa a quienes reciben los que no tienen dueño', function () {
    chatStepsWhenLate($this, chatStep('chat_pending', ['mode' => 'for', 'duration' => ['value' => 1, 'unit' => 'hours']]));
    $chat = $this->waitingChat();
    $this->later(31);
    expect($this->inside(fn () => InboxReminder::query()->sole())->user_id)->toBe('system');
    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect($this->inside(fn () => $chat->refresh())->status)->toBe('open')
        ->and(DB::table('notices')->where('kind', 'conversation.reminder')->where('user_id', $this->owner->id)->count())->toBe(1);
});

it('pone y quita etiquetas del chat; si ya no caben, lo dice', function () {
    chatStepsWhenLate($this, chatStep('chat_label', ['add' => ['Demorado'], 'remove' => ['Nuevo']]));
    $chat = $this->waitingChat(0, ['labels' => ['Nuevo', 'VIP']]);
    $full = $this->waitingChat(0, ['labels' => array_map(fn ($i) => "e{$i}", range(1, 10))], $this->flowContact('b@ejemplo.com', '+573001112233')->id);
    $this->later(31);
    expect($this->inside(fn () => $chat->refresh())->labels)->toBe(['VIP', 'Demorado'])->and($this->inside(fn () => $full->refresh())->labels)->toHaveCount(10);
    $steps = array_map(fn ($run) => $this->steps($run)['do'], $this->runs());
    expect(array_column($steps, 'outcome'))->toContain('continue')->toContain('skipped')
        ->and(collect($steps)->firstWhere('outcome', 'skipped')->details['reason'])->toBe('labels_full');
});

it('deja una nota con los datos de la persona, a nombre de la automatización', function () {
    $this->inside(fn () => Contact::query()->whereKey($this->contact->id)->first()->forceFill(['first_name' => 'Ana', 'city' => 'Cali'])->save());
    $flow = chatStepsWhenLate($this, chatStep('chat_note', ['text' => 'Nadie le contestó a {{ contacto.nombre }}, de {{ contacto.ciudad }}.']));
    $chat = $this->waitingChat();
    $this->later(31);
    $note = $this->inside(fn () => ConversationNote::query()->sole());
    expect($note->body)->toBe('Nadie le contestó a Ana, de Cali.')->and($note->user_id)->toBeNull()->and($note->flow_id)->toBe($flow->id);
    $shown = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}")->assertOk()->json('notes.0');
    expect($shown)->toMatchArray(['author' => 'La automatización «Nadie contesta»', 'by_ai' => false]);
});

it('prende la IA en ese chat si nadie llega, y la pausa', function () {
    $this->inside(fn () => AgentSettings::current($this->ws->id)->forceFill(['enabled' => true, 'default_mode' => 'auto'])->save());
    chatStepsWhenLate($this, chatStep('chat_ai', ['mode' => 'auto']));
    $chat = $this->waitingChat(0, ['ai_mode' => 'off', 'ai_hold' => 'team']);
    $this->later(31);
    $chat = $this->inside(fn () => $chat->refresh());
    expect($chat->ai_mode)->toBe('auto')->and($this->history($chat, 'ai_mode')[0]->actor)->toBe('flow');
});

it('sin la IA prendida en el negocio, o con alguien a quien ella no le responde, no la prende', function () {
    chatStepsWhenLate($this, chatStep('chat_ai', ['mode' => 'auto']));
    $chat = $this->waitingChat(0, ['ai_mode' => 'off', 'ai_hold' => 'team']);
    $this->later(31);
    expect($this->inside(fn () => $chat->refresh())->ai_mode)->toBe('off')->and($this->steps($this->runs()[0])['do']->details['reason'])->toBe('no_ai');
});

it('pasa el chat a un equipo: lo toma quien está y la historia dice quién lo pasó', function () {
    $ana = $this->seller('Ana');
    $luis = $this->seller('Luis');
    $sales = $this->team('Ventas', $luis);
    $flow = chatStepsWhenLate($this, chatStep('assign_agent', ['mode' => 'team', 'team_id' => $sales->publicId()]));
    $chat = $this->waitingChat(0, ['assignee_id' => $ana->id]);
    $this->later(31);
    $chat = $this->inside(fn () => $chat->refresh());
    expect($chat->assignee_id)->toBe($luis->id)->and($chat->team_id)->toBe($sales->id)
        ->and(array_map(fn ($e) => [$e->kind, $e->actor, $e->data['flow'] ?? null], $this->history($chat, 'team', 'assigned')))->toBe([['team', 'flow', $flow->publicId()], ['assigned', 'flow', $flow->publicId()]]);
});

it('a otra persona disponible: la que lo tiene y no contesta no se queda con él', function () {
    $ana = $this->seller('Ana');
    $luis = $this->seller('Luis');
    chatStepsWhenLate($this, chatStep('assign_agent', ['mode' => 'other']));
    $chat = $this->waitingChat(0, ['assignee_id' => $ana->id]);
    $this->later(31);
    expect($this->inside(fn () => $chat->refresh())->assignee_id)->toBe($luis->id);

    // Sin nadie más conectado sigue con ella, y el recorrido lo dice.
    $this->inside(fn () => DB::table('workspace_user')->where('user_id', $luis->id)->delete());
    $other = $this->waitingChat(0, ['assignee_id' => $ana->id], $this->flowContact('c@ejemplo.com', '+573001112244')->id);
    $this->later(31);
    expect($this->inside(fn () => $other->refresh())->assignee_id)->toBe($ana->id)
        ->and($this->steps($this->runs()[1])['do'])->outcome->toBe('skipped')->details->toMatchArray(['reason' => 'nobody_else']);
});

it('si alguien lo tomó mientras tanto, no se lo quita ni le cambia nada', function (array $node) {
    $ana = $this->seller('Ana');
    $luis = $this->seller('Luis');
    $sales = $this->team('Ventas', $luis);
    if (($node['config']['mode'] ?? '') === 'team') {
        $node['config']['team_id'] = $sales->publicId();
    }
    chatStepsWhenLate($this, self::waitStep(10, 'minutes'), $node, chatStep('update_attribute', ['key' => 'ya', 'value' => 'si'], 'end'));
    $chat = $this->waitingChat();
    $this->later(31);
    // La toma y todavía no le escribe: el cliente sigue esperando, pero ya es de ella.
    $this->inside(fn () => app(AssignConversation::class)->claim($chat->refresh(), $ana->id));
    $this->later(11);
    $chat = $this->inside(fn () => $chat->refresh());
    $steps = $this->steps($this->runs()[0]);
    expect($chat->assignee_id)->toBe($ana->id)->and($chat->team_id)->toBeNull()->and($chat->status)->toBe('open')->and($chat->labels ?? [])->toBe([])
        ->and($steps['do']->outcome)->toBe('skipped')->and($steps['do']->details['reason'])->toBe('taken')->and($steps['do']->details['by'])->toBe('usr_'.$ana->id)
        ->and($steps['end']->outcome)->toBe('continue');
})->with([
    'pasarlo a un equipo' => [chatStep('assign_agent', ['mode' => 'team'])],
    'cerrarlo' => [chatStep('chat_close')],
    'dejarlo en espera' => [chatStep('chat_pending', ['mode' => 'tomorrow'])],
    'etiquetarlo' => [chatStep('chat_label', ['add' => ['Demorado']])],
    'apagar la IA' => [chatStep('chat_ai', ['mode' => 'off'])],
]);

it('cuando ya le contestaron, lo que sigue tampoco se hace', function () {
    // La automatización pasó el chat (desde ahí ya no espera por ella) y Luis contestó: no se lo cierra a la hora.
    $luis = $this->seller('Luis');
    $sales = $this->team('Ventas', $luis);
    chatStepsWhenLate($this, chatStep('assign_agent', ['mode' => 'team', 'team_id' => $sales->publicId()], 'a'), self::waitStep(1, 'hours'), chatStep('chat_close'));
    $chat = $this->waitingChat();
    $this->later(31);
    $this->inside(fn () => ConversationEvent::record($this->ws->id, $chat->id, 'message', $luis->id, ['message' => 'msg_y']));
    $this->chat($chat, ['awaiting_since' => null, 'last_outbound_at' => now(), 'answered_at' => now()]);
    $this->later(61);
    expect($this->inside(fn () => $chat->refresh())->status)->toBe('open');
});

it('no hace nada, y lo dice, cuando no se puede', function (array $attrs, string $type, array $config, string $reason) {
    $this->waitingFlow(['type' => 'event', 'event' => 'order.paid', 'filters' => []], [chatStep($type, $config)]);
    if ($attrs !== ['none']) {
        $this->chat($this->chatOf(), array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $attrs));
    }
    $this->flowEvent('order.paid', ['order' => ['order_id' => '77', 'number' => '77', 'total' => '50000.00', 'currency' => 'COP', 'status' => 'processing']], $this->contact);
    $this->flowTick();
    $step = $this->steps($this->runs()[0])['do'];
    expect($step->outcome)->toBe('skipped')->and($step->details['reason'])->toBe($reason)->and($this->runs()[0]->status)->toBe('completed');
})->with([
    'no tiene chat' => [['none'], 'chat_label', ['add' => ['Compró']], 'no_chat'],
    'bloqueado' => [['blocked_at' => '2026-11-18 10:00:00'], 'chat_note', ['text' => 'Compró'], 'blocked'],
    'ya cerrado' => [['status' => 'closed'], 'chat_close', [], 'closed'],
    'cerrado no vuelve a quedar en espera' => [['status' => 'closed'], 'chat_pending', ['mode' => 'tomorrow'], 'closed'],
    'una respuesta de la IA espera que la aprueben' => [['ai_hold' => 'review'], 'chat_close', [], 'review'],
    'una acción en curso' => [['ai_hold' => 'task'], 'chat_ai', ['mode' => 'off'], 'chat_busy'],
    'ya tenía esa etiqueta' => [['labels' => ['Compró']], 'chat_label', ['add' => ['Compró']], 'same'],
]);

it('en una prueba y en el grupo de control no toca el chat', function () {
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'), [chatStep('chat_close')], ['holdout_pct' => 50]);
    $this->inside(fn () => $flow->forceFill(['holdout_pct' => 100])->save());
    $chat = $this->waitingChat();
    $this->later(31);
    expect($this->inside(fn () => $chat->refresh())->status)->toBe('open')->and($this->steps($this->runs()[0])['do']->outcome)->toBe('skipped_holdout');
});

it('revisa lo que falta antes de publicar', function (array $node, string $message) {
    $this->ws->forceFill(['settings' => ['inbox' => ['close' => ['mode' => 'required']]] + (array) $this->ws->settings])->save();
    try {
        $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'), [$node]);
        $this->fail('Se publicó');
    } catch (InvalidFlow $e) {
        expect(implode(' ', array_merge(...array_values($e->errors))))->toContain($message);
    }
})->with([
    'el negocio pide decir cómo terminó' => [chatStep('chat_close'), 'Elige cómo termina el chat'],
    'un resultado que no existe' => [chatStep('chat_close', ['outcome' => 'nada']), 'ya no está en tu lista'],
    'más de un día en espera' => [chatStep('chat_pending', ['mode' => 'for', 'duration' => ['value' => 25, 'unit' => 'hours']]), 'hasta un día'],
    'sin etiquetas' => [chatStep('chat_label', ['add' => []]), 'al menos una etiqueta'],
    'una nota vacía' => [chatStep('chat_note', ['text' => ' ']), 'Escribe la nota'],
    'una nota con un dato que no existe' => [chatStep('chat_note', ['text' => '{{ carrito.url }}']), 'carrito.url'],
    'la IA sin decir qué' => [chatStep('chat_ai', ['mode' => 'x']), 'prender o pausar'],
    'un equipo borrado' => [chatStep('assign_agent', ['mode' => 'team', 'team_id' => 'itm_01HZZZZZZZZZZZZZZZZZZZZZZZ']), 'equipo'],
]);

it('un equipo que se borró después no mueve nada', function () {
    $sales = $this->team('Ventas', $this->seller('Luis'));
    chatStepsWhenLate($this, chatStep('assign_agent', ['mode' => 'team', 'team_id' => $sales->publicId()]));
    $chat = $this->waitingChat();
    $this->inside(fn () => $sales->delete());
    $this->later(31);
    expect($this->inside(fn () => $chat->refresh())->assignee_id)->toBeNull()->and($this->steps($this->runs()[0])['do']->details['reason'])->toBe('team_gone');
});

it('«Deshacer» de quien atiende sigue sirviendo después de una automatización', function () {
    $ana = $this->seller('Ana');
    $chat = $this->waitingChat(0, ['labels' => ['VIP']]);
    chatStepsWhenLate($this, chatStep('chat_label', ['add' => ['Demorado']]));
    $undo = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/bulk", ['action' => 'assign', 'conversations' => [$chat->publicId()], 'user_id' => 'usr_'.$ana->id])->assertOk()->json('undo');
    $this->later(31);
    expect($this->inside(fn () => $chat->refresh())->labels)->toBe(['VIP', 'Demorado']);
    $this->travel(-31)->minutes();
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/bulk/undo", ['token' => $undo])->assertOk();
    expect($this->inside(fn () => $chat->refresh()))->assignee_id->toBeNull()->labels->toBe(['VIP', 'Demorado']);
});
