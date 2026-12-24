<?php

use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use Illuminate\Support\Str;
use Tests\Feature\Agent\Support\OrderCheckFixtures;

/*
 * «Te confirmo y vuelvo» con un pedido (0.87.0, docs/diseno/agente-pregunta-equipo.md §3), de punta a punta: cuándo queda de avisar,
 * que avise una sola vez apenas hay novedad y que nunca se quede callado.
 */
uses(OrderCheckFixtures::class);

const SALIO = '¡Buenas noticias! Tu pedido 10683 ya salió con Servientrega, guía SV123456.';

beforeEach(function () {
    $this->setUpOrderChecks();
});

it('queda de avisar después de consultar el pedido y guarda cómo estaba', function () {
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->callTool('check_later', ['order_number' => '10683', 'waiting_for' => 'shipment'])
        ->reply('Todavía no ha salido: está en preparación. Te aviso por aquí apenas salga.');
    $this->says('¿Ya salió mi pedido 10683?');

    expect($this->received())->toBe(['Todavía no ha salido: está en preparación. Te aviso por aquí apenas salga.'])->and($ai->requests)->toHaveCount(1)
        ->and($ai->requests[0]['tools'])->toContain('check_later')->and($ai->requests[0]['request']->system)->toContain('check_later');
    $check = $this->check();
    expect($check->status)->toBe('pending')->and($check->order_number)->toBe('10683')->and($check->waiting_for)->toBe('shipment')->and($check->site_id)->toBe($this->shop->id)
        ->and($check->contact_id)->toBe($this->contact->id)->and($check->conversation_id)->toBe($this->chat()->id)->and($check->attempts)->toBe(0)
        ->and($check->seen)->toEqual(['status' => 'processing', 'paid' => true, 'shipment' => null, 'guides' => []])
        ->and($check->next_at->equalTo($check->created_at->copy()->addHours(2)))->toBeTrue()
        ->and($check->turn_id)->toBe(($this->in)(fn () => AgentTurn::query()->sole()->id));
    // Queda en la historia del chat y la IA sigue atendiendo.
    expect($this->history('order_check'))->toBe(['{"number":"10683","waiting_for":"shipment"}'])->and($this->chat()->ai_mode)->toBe('auto')->and($this->chat()->ai_hold)->toBeNull();
});

it('no queda de avisar sin consultar el pedido, ni de algo que ya pasó', function () {
    // Sin consultarlo, la herramienta le dice que lo consulte.
    $ai = FakeAiGateway::install()->callTool('check_later', ['order_number' => '10683', 'waiting_for' => 'shipment'])->reply('¿Me confirmas el número de tu pedido?');
    $this->says('¿Ya salió mi pedido?');
    expect(json_encode($ai->requests, JSON_UNESCAPED_UNICODE))->not->toBeEmpty()->and(($this->in)(fn () => OrderCheck::query()->count()))->toBe(0);

    // Ya está pagado: se le dice, sin prometer nada, y ese pago sí se puede dar por bueno porque lo dice la tienda.
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->callTool('check_later', ['order_number' => '10683', 'waiting_for' => 'payment'])
        ->reply('Sí, ya recibimos el pago de tu pedido 10683 y está en preparación.');
    $this->says('¿Ya les llegó el pago del pedido 10683?');
    expect(last($this->received()))->toBe('Sí, ya recibimos el pago de tu pedido 10683 y está en preparación.')->and(($this->in)(fn () => OrderCheck::query()->count()))->toBe(0);

    // Ya lo entregaron.
    $this->storeSays('completed', 'Completado', [['provider' => 'Servientrega', 'number' => 'SV1', 'url' => null, 'status' => 'delivered']]);
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->callTool('check_later', ['order_number' => '10683', 'waiting_for' => 'shipment'])
        ->reply('Tu pedido 10683 aparece como entregado.');
    $this->says('¿Y ya llegó?');
    expect(last($this->received()))->toBe('Tu pedido 10683 aparece como entregado.')->and(($this->in)(fn () => OrderCheck::query()->count()))->toBe(0);
});

it('una promesa por pedido: si espera otra cosa se amplía, y con tres no promete más', function () {
    $this->storeSays('pending', 'Pendiente de pago');
    $this->promise();
    $this->travel(30)->minutes();
    $first = $this->check();
    $this->promise('payment', 'Sigue en preparación; te aviso por aquí apenas haya novedad.');
    expect(($this->in)(fn () => OrderCheck::query()->count()))->toBe(1)->and($this->check()->waiting_for)->toBe('status')
        ->and($this->check()->created_at->equalTo($first->created_at))->toBeTrue()->and($this->history('order_check'))->toHaveCount(1);

    $this->promise(number: '10684');
    $this->promise(number: '10685');
    // El cuarto: lo consulta y le dice cómo va, sin prometer.
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10686'])->callTool('check_later', ['order_number' => '10686', 'waiting_for' => 'shipment'])
        ->reply('El 10686 también está en preparación.');
    $this->says('¿Y el 10686?');
    expect(($this->in)(fn () => OrderCheck::query()->pluck('order_number')->sort()->values()->all()))->toBe(['10683', '10684', '10685'])
        ->and(last($this->received()))->toBe('El 10686 también está en preparación.');
});

it('si promete avisar y se le olvida la herramienta, la promesa vale igual', function () {
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->reply('Está en preparación. Te aviso por aquí cuando lo despachen.');
    $this->says('¿Cómo va mi pedido 10683?');
    expect($this->received())->toBe(['Está en preparación. Te aviso por aquí cuando lo despachen.'])->and($ai->requests)->toHaveCount(1)
        ->and($this->check()->status)->toBe('pending')->and($this->check()->waiting_for)->toBe('shipment')->and($this->chat()->ai_mode)->toBe('auto');

    // Lo mismo con lo que el dueño eligió «Te pasa el chat»: no le pregunta al equipo, pero de un pedido sí avisa.
    ($this->in)(fn () => OrderCheck::query()->delete());
    ($this->in)(fn () => AgentSettings::query()->sole()->forceFill(['handoff_rules' => ['unknown_answer' => 'handoff'] + AgentSettings::defaultHandoff()])->save());
    $this->storeSays('pending', 'Pendiente de pago');
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->reply('Todavía no aparece el pago. Te confirmo por aquí apenas entre.');
    $this->says('¿Ya entró el pago del 10683?');
    expect($this->check()->waiting_for)->toBe('payment')->and($this->chat()->ai_mode)->toBe('auto');
});

it('apenas sale le escribe una sola vez, con lo que dice la tienda', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->travel(40)->minutes();
    $this->ships('shipped');
    // Primero le da unos minutos al flujo de la tienda.
    $ai = FakeAiGateway::install()->reply(SALIO);
    $this->review(2);
    expect($this->received())->toHaveCount(1);

    $this->review(5);
    expect($this->received())->toHaveCount(2)->and(last($this->received()))->toBe(SALIO)->and($ai->requests)->toHaveCount(1);
    $note = last($ai->requests[0]['request']->messages)['content'];
    expect(json_encode($note, JSON_UNESCAPED_UNICODE))->toContain('Quedaste de avisarle')->toContain('ya salió')->toContain('SV123456');
    $check->refresh();
    expect($check->status)->toBe('told')->and($check->reply_turn_id)->not->toBeNull()->and($this->looks)->toBe(1); // no hizo falta preguntarle a la tienda

    // Otra revisión, o el mismo trabajo repetido, no lo dicen otra vez.
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    $this->ships('in_transit');
    $this->review(20);
    expect($this->received())->toHaveCount(2)->and($this->chat()->ai_hold)->toBeNull()->and($this->chat()->awaiting_since)->toBeNull();
});

it('si un flujo o una persona ya se lo contó, no lo repite', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    $this->flowTold('shipped', '¡Hola, Ana! Tu pedido 10683 ya va en camino. Guía SV123456.');
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('already_told');

    // Con una plantilla que dice otra cosa, basta con que el flujo sea el de ese envío.
    $check = $this->promise(reply: 'Va con la transportadora. Te aviso por aquí apenas haya novedad.');
    $this->ships('out_for_delivery');
    $this->flowTold('out_for_delivery', '¡Hoy es el día!');
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    expect($this->received())->toHaveCount(2)->and($check->refresh()->status)->toBe('already_told');

    // Una persona del equipo se lo dijo, y la IA siguió atendiendo.
    $check = $this->promise(reply: 'Está en reparto. Te aviso por aquí apenas haya novedad.');
    $this->ships('delivered');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/messages", ['type' => 'text', 'text' => 'Ana, tu pedido ya fue entregado en portería', 'client_id' => (string) Str::uuid(), 'keep_ai' => true])->assertSuccessful();
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    expect($this->received())->toHaveCount(4)->and($check->refresh()->status)->toBe('already_told');
});

it('un flujo que todavía le va a escribir va primero, y si no lo hace avisa la IA', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    $run = $this->flowTold('shipped', '', 'waiting');
    FakeAiGateway::install()->reply(SALIO);
    $this->review();
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('pending');
    ($this->in)(fn () => $run->forceFill(['status' => 'exited', 'next_run_at' => null])->save());
    $this->review();
    expect(last($this->received()))->toBe(SALIO)->and($check->refresh()->status)->toBe('told');
});

it('de noche espera a la mañana', function () {
    $this->hubOrder('processing');
    $this->travelTo(now()->setTimezone('America/Bogota')->setTime(20, 0));
    $check = $this->promise();
    $this->travelTo(now()->setTimezone('America/Bogota')->setTime(21, 30));
    $this->ships('shipped');
    FakeAiGateway::install()->reply(SALIO);
    $this->review(); // 9:40 p. m.
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('pending');
    $this->travelTo(now()->setTimezone('America/Bogota')->addDay()->setTime(6, 40));
    $this->review(); // 6:50 a. m.
    expect($this->received())->toHaveCount(1);
    $this->review(); // 7:00 a. m.
    expect(last($this->received()))->toBe(SALIO)->and($check->refresh()->status)->toBe('told');
});

it('con las 24 horas cerradas se lo deja a una persona, con el botón de la plantilla', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    ($this->in)(fn () => Conversation::query()->update(['window_expires_at' => now()->addMinutes(5)]));
    $this->ships('shipped');
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    $c = $this->chat();
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('team')->and($check->reason)->toBe('window')
        ->and($c->handoff_reason)->toBe('promise_pending')->and($c->ai_mode)->toBe('auto')->and($c->awaiting_since)->not->toBeNull()
        ->and($c->handoff_summary)->toContain('10683')->toContain('ya salió')->toContain('SV123456');
    // Un solo aviso, con lo que hay que decirle.
    $notice = ($this->in)(fn () => Notice::query()->sole());
    expect($notice->kind)->toBe('agent.order_news')->and($notice->title)->toBe('Avísale a Ana de su pedido 10683: ya salió')->and($notice->body)->toContain('24 horas')
        ->and($notice->url)->toEndWith('/bandeja/'.$c->publicId().'?accion=plantilla');
    expect(collect($this->push->sent)->last()['actions'][0]['action'])->toBe('template');
    // Otra revisión no avisa de nuevo.
    $this->review();
    expect(($this->in)(fn () => Notice::query()->count()))->toBe(1)->and(($this->in)(fn () => ConversationNote::query()->count()))->toBe(1);

    // El cliente vuelve a escribir: se lo dice la IA y el chat deja de esperar a una persona.
    FakeAiGateway::install()->reply(SALIO);
    $this->says('Hola, ¿qué pasó con mi pedido?');
    expect(last($this->received()))->toBe(SALIO)->and($check->refresh()->status)->toBe('told')->and($this->chat()->ai_hold)->toBeNull();
});

it('si una persona tiene el chat, se lo cuenta a ella y no al cliente', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $pedro = $this->teammate();
    $this->giveChatTo($pedro);
    $this->actingAs($pedro)->postJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}/take")->assertOk();
    ($this->in)(fn () => Notice::query()->delete());
    $this->ships('shipped');
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    $c = $this->chat();
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('team')->and($check->reason)->toBe('taken')->and($c->handoff_reason)->toBeNull()
        ->and($c->assignee_id)->toBe($pedro->id)->and($c->awaiting_since)->not->toBeNull();
    $note = ($this->in)(fn () => ConversationNote::query()->sole());
    expect($note->body)->toContain('10683')->toContain('ya salió')->and($note->user_id)->toBeNull();
    $notice = ($this->in)(fn () => Notice::query()->sole());
    expect($notice->user_id)->toBe($pedro->id)->and($notice->title)->toBe('Avísale a Ana de su pedido 10683: ya salió')->and($notice->url)->toEndWith('?accion=responder');
});

it('en un chat que ya se cerró también cumple, sin abrirlo', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}", ['status' => 'closed'])->assertOk();
    expect($check->refresh()->status)->toBe('pending');
    $this->ships('shipped');
    $ai = FakeAiGateway::install();
    $this->review();
    expect(last($this->received()))->toStartWith('Tu pedido 10683 ya salió. Va con Servientrega, guía SV123456. Síguelo aquí: http')->and($ai->requests)->toHaveCount(0)
        ->and($check->refresh()->status)->toBe('told')->and($this->chat()->status)->toBe('closed');
});

it('mira a las 2, 8 y 20 horas, y si no hubo novedad lo dice y pasa el chat', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    FakeAiGateway::install()->reply('No debería salir.');
    $at = [];
    for ($i = 0; $i < 6 * 23; $i++) {
        $before = $this->looks;
        $this->review();
        if ($this->looks > $before) {
            $at[] = (int) round($check->created_at->diffInMinutes(now(), true) / 60);
        }
    }
    expect($at)->toBe([2, 8, 21]) // la de las 20 horas cae a las 6 a. m. y espera a las 7
        ->and(array_slice($this->received(), 1))->toBe(['Te cuento de tu pedido 10683: todavía no ha salido, sigue en «En preparación». Le pedí al equipo que lo revise y te escriben por aquí.']);
    $c = $this->chat();
    expect($check->refresh()->status)->toBe('expired')->and($c->handoff_reason)->toBe('promise_pending')->and($c->ai_mode)->toBe('auto')->and($c->awaiting_since)->not->toBeNull()
        ->and($c->handoff_summary)->toContain('10683')->toContain('En preparación');
    // Un solo aviso, que dice qué revisar.
    $notice = ($this->in)(fn () => Notice::query()->sole());
    expect($notice->kind)->toBe('agent.order_news')->and($notice->title)->toBe('Revisa el pedido 10683 de Ana')->and($notice->body)->toBe('La IA quedó de avisarle y no hubo novedad. Ya le dijo que tu equipo lo revisa.');
});

it('si la tienda no responde, no dice que el pedido no ha salido', function () {
    $check = $this->promise();
    $this->store = [];
    for ($i = 0; $i < 6 * 22; $i++) {
        $this->review();
    }
    expect(array_slice($this->received(), 1))->toBe(['No he podido revisar tu pedido 10683. Le pedí al equipo que lo revise y te escriben por aquí.'])
        ->and($check->refresh()->status)->toBe('expired')->and($check->reason)->toBe('unknown')->and($this->chat()->handoff_reason)->toBe('promise_pending');
});

it('si la tienda ya lo sabe y el hub no, también lo cuenta', function () {
    $check = $this->promise();
    $this->storeSays('processing', 'En preparación', [['provider' => 'Servientrega', 'number' => 'SV123456', 'url' => 'https://servientrega.test/SV123456', 'status' => 'shipped']]);
    FakeAiGateway::install()->reply(SALIO);
    $this->review(121);
    expect($this->received())->toHaveCount(1)->and($check->refresh()->news['kind'])->toBe('shipped'); // se le dan unos minutos al flujo
    $this->review();
    expect(last($this->received()))->toBe(SALIO)->and($check->refresh()->status)->toBe('told');
});

it('un pedido que ya no está en la tienda lo revisa una persona', function () {
    $check = $this->promise();
    $this->store = null;
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review(121);
    $this->review();
    expect($this->received())->toHaveCount(1)->and($check->refresh()->status)->toBe('team')->and($check->reason)->toBe('gone')->and($this->chat()->handoff_reason)->toBe('promise_pending');
    expect(($this->in)(fn () => Notice::query()->sole()->title))->toBe('Revisa el pedido 10683 de Ana');
});

it('sin la IA la novedad sale igual, con un texto fijo y una sola vez', function (string $why) {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    $ai = FakeAiGateway::install();
    if ($why === 'cupo') {
        $ai->failWith('budget');
    } elseif ($why === 'caida') {
        $ai->failWith('provider')->failWith('provider')->failWith('provider')->failWith('provider');
    } elseif ($why === 'inventa') {
        $ai->reply('Tu pedido 10683 llega mañana a las 3:00 p. m. por $45.000.')->reply('Tu pedido 10683 llega mañana a las 3:00 p. m. por $45.000.')->reply('Tu pedido 10683 llega mañana a las 3:00 p. m. por $45.000.');
    } else {
        $ai->refuse();
    }
    $this->review();
    $this->review();
    expect($this->received())->toHaveCount(2)->and(last($this->received()))->toStartWith('Tu pedido 10683 ya salió. Va con Servientrega, guía SV123456.')
        ->and($check->refresh()->status)->toBe('told')->and($this->chat()->ai_hold)->toBeNull();
})->with(['cupo', 'caida', 'inventa', 'rechaza']);

it('si el cliente escribe mientras la IA redacta, le contesta todo junto y una sola vez', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    FakeAiGateway::install()->during(function () {
        $this->pending = $this->arrives('Hola, ¿ya salió? ¿Y puedo cambiar la dirección?');
    })->reply(SALIO)->reply(SALIO.' La dirección ya no se puede cambiar.')->reply('No debería salir.');
    $this->review();
    $this->attend($this->pending);
    $this->review();
    expect($this->received())->toHaveCount(2)->and(last($this->received()))->toBe(SALIO.' La dirección ya no se puede cambiar.')->and($check->refresh()->status)->toBe('told');
});

it('si pregunta antes, le contesta con lo de ese momento y la promesa sigue', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->reply('Sigue en preparación. Te aviso por aquí apenas salga.');
    $this->says('¿Y ya salió?');
    expect(last($this->received()))->toBe('Sigue en preparación. Te aviso por aquí apenas salga.')->and($check->refresh()->status)->toBe('pending')
        ->and(($this->in)(fn () => OrderCheck::query()->count()))->toBe(1)
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Quedaste de avisarle a la persona de su pedido 10683');

    // Ya hay novedad y todavía no se le había dicho: va en esta respuesta y la promesa queda cumplida.
    $this->ships('shipped');
    $ai = FakeAiGateway::install()->reply('Sí, abrimos los sábados de 9 a 1.')->reply('Sí, abrimos los sábados. Y tu pedido 10683 ya salió, guía SV123456.');
    $this->says('¿Abren los sábados?');
    expect(last($this->received()))->toBe('Sí, abrimos los sábados. Y tu pedido 10683 ya salió, guía SV123456.')->and($ai->requests)->toHaveCount(2)
        ->and($check->refresh()->status)->toBe('told');
    FakeAiGateway::install()->reply('No debería salir.');
    $this->review();
    expect($this->received())->toHaveCount(3);
});

it('le avisa cuando entra el pago, y ese pago sí lo puede dar por bueno', function () {
    $this->storeSays('pending', 'Pendiente de pago');
    $this->hubOrder('pending', false);
    $check = $this->promise('payment', 'Todavía no aparece el pago. Te aviso por aquí apenas entre.');
    expect($check->seen['paid'])->toBeFalse();
    $this->travel(20)->minutes();
    $this->hubOrder('processing');
    FakeAiGateway::install()->reply('¡Listo, Ana! Ya recibimos el pago de tu pedido 10683 y lo estamos preparando.');
    $this->review();
    expect(last($this->received()))->toBe('¡Listo, Ana! Ya recibimos el pago de tu pedido 10683 y lo estamos preparando.')->and($check->refresh()->status)->toBe('told');
});

it('un mensaje con la novedad que no llega le queda a una persona', function () {
    $this->hubOrder('processing');
    $check = $this->promise();
    $this->ships('shipped');
    FakeAiGateway::install()->reply(SALIO);
    $this->review();
    $message = ($this->in)(fn () => Message::query()->where('direction', 'out')->orderByDesc('id')->firstOrFail());
    ($this->in)(function () use ($message): void {
        $message->forceFill(['status' => 'failed', 'error_code' => '131026'])->save();
        app(Undelivered::class)->handle($message);
    });
    expect($check->refresh()->status)->toBe('team')->and($check->reason)->toBe('channel')->and($this->chat()->awaiting_since)->not->toBeNull();
});
