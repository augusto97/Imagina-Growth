<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\PersonalActions;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Intelligence\Ai\Agent\Tools\IdentityGate;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Notices\Models\Notice;
use App\Domain\Sheets\Models\SheetLink;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Finder\Finder;

require_once __DIR__.'/../Messaging/Support/WebChatCheckFixtures.php';
require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * El agente en el chat de la web con «Comprobar quién es» (0.90.0, docs/diseno/conexiones-abiertas.md §6): lo que es de alguien lo pide con
 * un código, en un solo lugar para todas las herramientas; apenas lo comprueba, contesta lo que ya le había preguntado. Apagado, todo
 * sigue igual que antes.
 */

beforeEach(function () {
    checkSetUp($this);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'persona_name' => 'Sofía',
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->push = FakePushNotifier::install();
    // La tienda: el pedido 1045 es de Ana y el 2000, de Luis.
    $this->asked = [];
    $this->owners = ['1045' => 'ana@correo.co', '2000' => 'luis@correo.co'];
    Http::fake(['tienda.co/*' => function (HttpRequest $request) {
        $body = json_decode($request->body(), true);
        if ($body['command'] !== 'order.status') {
            return Http::response(['ok' => false], 400);
        }
        $this->asked[] = $body['args'];

        return ($this->owners[$body['args']['number']] ?? '-') === ($body['args']['email'] ?? null)
            ? Http::response(['ok' => true, 'data' => ['status' => 'processing', 'status_label' => 'En preparación', 'total' => '282000.00', 'currency' => 'COP', 'created_at' => '2027-11-20T10:00:00Z']])
            : Http::response(['ok' => false, 'error' => ['code' => 'not_found']], 404);
    }]);
});

/** El último turno del agente, con lo que devolvió cada herramienta. */
function wciTurn($test): AgentTurn
{
    return ($test->in)(fn () => AgentTurn::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
}

/** @return array<string, mixed> */
function wciOut(AgentTurn $turn, int $call = 0): array
{
    return (array) json_decode((string) ($turn->tool_calls[$call]['output'] ?? ''), true);
}

/** @return list<string> lo que ve en el chat, en orden */
function wciSees($test, string $token): array
{
    return array_column(checkPoll($test, $token)->assertOk()->json('messages'), 'text');
}

/** @param  array<string, mixed>  $attrs */
function wciOrder($test, Contact $contact, string $number, array $attrs = []): Order
{
    return ($test->in)(fn () => Order::query()->create($attrs + ['workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'contact_id' => $contact->id, 'external_id' => $number, 'number' => $number,
        'status' => 'processing', 'is_paid' => true, 'total' => '282000.00', 'currency' => 'COP', 'created_at' => now()->subDays(3)]));
}

/** Pregunta por su pedido y comprueba que es Ana. Devuelve el `chat_token` con el que sigue. */
function wciProves($test, FakeAiGateway $ai, string $text = '¿Dónde va mi pedido 1045?', string $to = 'ana@correo.co', array $extra = []): string
{
    $ai->callTool('get_order_status', ['order_number' => '1045'])->reply('Para contarte cómo va, comprueba que eres tú en la tarjeta de abajo.');
    $token = checkSay($test, $text, null, $extra)->assertCreated()->json('chat_token');
    checkPost($test, 'chat/check', ['chat_token' => $token, 'to' => $to])->assertOk();
    $test->travel(20)->seconds(); // lo que tarda en abrir el correo

    return $token;
}

it('pregunta por su pedido, comprueba quién es y el agente contesta lo que ya había preguntado', function () {
    $ai = FakeAiGateway::install();
    $token = wciProves($this, $ai);
    // Antes de comprobarlo: ni una consulta a la tienda, y la IA sabe que falta y que la tarjeta ya está a la vista.
    $first = wciTurn($this);
    expect($this->asked)->toBe([])->and($first->status)->toBe('replied')->and(wciOut($first))->toMatchArray(['needs_identity' => true])
        ->and(wciOut($first)['message'])->toContain('tarjeta')->toContain('No le pidas')
        ->and(wciSees($this, $token))->toBe(['¿Dónde va mi pedido 1045?', 'Para contarte cómo va, comprueba que eres tú en la tarjeta de abajo.']);

    $ai->callTool('get_order_status', ['order_number' => '1045'])->reply('Ana, tu pedido 1045 está en preparación.');
    $code = checkLastCode();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $code])->assertOk()->json('chat_token');
    expect(wciSees($this, $mine))->toBe(['¿Dónde va mi pedido 1045?', 'Para contarte cómo va, comprueba que eres tú en la tarjeta de abajo.', 'Ana, tu pedido 1045 está en preparación.'])
        ->and($this->asked)->toBe([['number' => '1045', 'email' => 'ana@correo.co']]);

    // A la IA no le llegó ni el código ni el correo; sí que ya lo comprobó y qué había preguntado.
    $said = json_encode(collect($ai->requests)->map(fn ($r) => [$r['request']->system, $r['request']->messages])->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expect($said)->not->toContain($code)->not->toContain('ana@correo.co')->toContain('La persona acaba de comprobar quién es')->toContain('Había escrito: «¿Dónde va mi pedido 1045?»');
    expect($ai->pending())->toBe(0)->and(wciTurn($this)->status)->toBe('replied');
});

it('ni el número del pedido ni el correo bastan: el código le llega a ese correo y a nadie más', function () {
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '1045'])->reply('Si tenemos ese correo, te llegó un código de seis números. Escríbelo en la tarjeta.');
    $sent = checkSay($this, '¿Cómo va el pedido 1045? Mi correo es ana@correo.co')->assertCreated();
    expect($this->asked)->toBe([])->and($sent->json('check'))->toMatchArray(['step' => 'code', 'channel' => 'email', 'to' => 'a•••@correo.co'])
        ->and(array_column(checkMails(), 'to'))->toBe(['ana@correo.co'])->and(wciOut(wciTurn($this))['message'])->toContain('código');

    // Con un correo que no es de nadie, la misma tarjeta y lo mismo para la IA. No sale nada.
    $ai->callTool('get_order_status', ['order_number' => '1045'])->reply('Si tenemos ese correo, te llegó un código de seis números. Escríbelo en la tarjeta.');
    $known = wciOut(wciTurn($this));
    $other = checkSay($this, '¿Cómo va el pedido 1045? Mi correo es nadie@correo.co', null, ['aid' => 'aid-otra-0001'])->assertCreated();
    expect($other->json('check'))->toBe(array_merge($sent->json('check'), ['to' => 'n•••@correo.co']))->and(checkMails())->toHaveCount(1)->and(wciOut(wciTurn($this)))->toBe($known)->and($this->asked)->toBe([]);
});

it('ya comprobado, consulta solo lo suyo', function () {
    $ai = FakeAiGateway::install();
    $token = wciProves($this, $ai);
    $ai->reply('Tu pedido 1045 va en camino.');
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');

    // El de otra persona, como si no existiera, aunque sepa el número.
    $ai->callTool('get_order_status', ['order_number' => '2000'])->reply('No encuentro ese pedido entre los tuyos.');
    checkSay($this, '¿Y el 2000?', $mine)->assertCreated();
    expect(wciOut(wciTurn($this)))->toMatchArray(['found' => false, 'order_number' => '2000'])->and(end($this->asked))->toBe(['number' => '2000', 'email' => 'ana@correo.co']);

    // Sin el número: el último, con los otros que tiene. El de Luis no aparece.
    $luis = checkPerson($this, 'Luis', 'luis@correo.co');
    wciOrder($this, $luis, '2000');
    wciOrder($this, $this->ana, '900', ['total' => '50000.00', 'status' => 'completed', 'created_at' => now()->subDays(40)]);
    wciOrder($this, $this->ana, '1045');
    $ai->callTool('get_order_status', ['order_number' => null])->reply('Tu último pedido es el 1045 y está en preparación.');
    checkSay($this, '¿Qué pedidos tengo?', $mine)->assertCreated();
    $out = wciOut(wciTurn($this));
    expect($out)->toMatchArray(['found' => true, 'order_number' => '1045', 'status_label' => 'En preparación'])->and(array_column($out['others'], 'order_number'))->toBe(['900'])
        ->and(json_encode($out))->not->toContain('"2000"');

    // La tienda dice que ese pedido no va con su correo (lo hizo con otro), pero es suyo: se le dice lo que ya sabe el sistema.
    $this->owners['1045'] = 'ana.trabajo@correo.co';
    $ai->callTool('get_order_status', ['order_number' => '1045'])->reply('Tu pedido 1045 sigue en preparación.');
    checkSay($this, '¿Y el 1045?', $mine)->assertCreated();
    expect(wciOut(wciTurn($this)))->toMatchArray(['found' => true, 'order_number' => '1045', 'total' => '282000.00']);
});

it('apagado, el agente trabaja exactamente igual que antes', function () {
    $ai = FakeAiGateway::install();
    checkSwitch($this, $this->widget, false);
    $ai->callTool('get_order_status', ['order_number' => '1045', 'email' => 'ana@correo.co', 'phone' => null])->reply('Tu pedido 1045 está en preparación.');
    $sent = checkSay($this, 'Mi pedido es el 1045 y mi correo ana@correo.co')->assertCreated();
    $request = $ai->requests[0];
    expect($sent->json('check'))->toBeNull()->and($this->asked)->toBe([['number' => '1045', 'email' => 'ana@correo.co']])
        ->and($request['tools'])->not->toContain('check_identity')->not->toContain('request_order_change')
        ->and($request['request']->system)->toContain('Para el estado de un pedido pide el número del pedido y el correo o el teléfono con que se hizo')->not->toContain('comprueba quién es')
        ->and(json_encode($request['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain('Quién es:')
        ->and(($this->in)(fn () => WebChatCheck::query()->count()))->toBe(0)->and(checkMails())->toBe([]);
});

it('en el prompt queda la regla y lo que no es de nadie sigue sin pedir nada', function () {
    $ai = FakeAiGateway::install()->reply('Sí, enviamos a toda Colombia.');
    $sent = checkSay($this, '¿Hacen envíos?')->assertCreated();
    $request = $ai->requests[0];
    expect($sent->json('check'))->toBeNull()->and($request['tools'])->toContain('check_identity', 'get_order_status', 'request_order_change')
        ->and($request['request']->system)->toContain('check_identity')->toContain('no digas si está o no registrada')->not->toContain('el correo o el teléfono con que se hizo')
        ->and(json_encode($request['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Quién es: todavía no lo ha comprobado');
});

it('«ya soy cliente», sin otra herramienta: check_identity abre la tarjeta una sola vez y, comprobado, ya no pide nada', function () {
    $ai = FakeAiGateway::install()->callTool('check_identity', [])->callTool('get_loyalty_balance', [])->reply('Comprueba que eres tú en la tarjeta y seguimos.');
    $token = checkSay($this, 'Ya soy cliente, quiero saber qué tengo')->assertCreated()->assertJsonPath('check.step', 'to')->json('chat_token');
    $turn = wciTurn($this);
    expect(wciOut($turn, 0))->toMatchArray(['needs_identity' => true])->and(wciOut($turn, 1))->toMatchArray(['needs_identity' => true])
        ->and(($this->in)(fn () => WebChatCheck::query()->count()))->toBe(1)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'identity_check')->count()))->toBe(1);

    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $this->travel(20)->seconds();
    $ai->callTool('check_identity', [])->reply('Listo, Ana. ¿Qué quieres revisar?');
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk();
    $request = end($ai->requests);
    expect(wciOut(wciTurn($this)))->toMatchArray(['verified' => true])->and(json_encode($request['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Quién es: lo comprobó')->toContain('La persona se llama Ana.');
});

it('no le cuenta a la IA nada de una persona que solo se conoce por un enlace de correo o por lo que escribió', function () {
    // El navegador ya es de Ana porque abrió un enlace que le llegó: no basta para tratarlo como si fuera ella.
    ($this->in)(function (): void {
        $this->ana->forceFill(['orders_count' => 4, 'last_order_at' => now()->subDays(3)])->save();
        ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'type' => 'anonymous_id', 'value' => 'aid-visita-0001', 'site_id' => $this->site->id, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'facts' => [['key' => 'talla', 'text' => 'Usa talla 38']], 'pending' => 'Espera su cambio']);
    });
    $ai = FakeAiGateway::install()->callTool('get_loyalty_balance', [])->reply('Comprueba que eres tú en la tarjeta de abajo.');
    $token = checkSay($this, '¿Cuántos puntos tengo?')->assertCreated()->assertJsonPath('check.step', 'to')->json('chat_token');
    $context = json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect(checkChat($this, $token)->contact_id)->not->toBe($this->ana->id)->and($context)->not->toContain('Ana')->not->toContain('compras')->not->toContain('talla 38')
        ->and(wciOut(wciTurn($this)))->toMatchArray(['needs_identity' => true]);
});

it('la cita que se agendó en ese mismo chat se puede ver y mover sin comprobar nada; las demás, no', function () {
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $service = bookingService($this->ws, ['name' => 'Corte', 'slug' => 'corte']);
    $ai = FakeAiGateway::install()->reply('¡Hola!');
    $token = checkSay($this, 'Hola')->assertCreated()->json('chat_token');
    $chat = checkChat($this, $token);
    $book = fn (string $day): Appointment => ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'service_id' => $service->id, 'contact_id' => $chat->contact_id, 'status' => 'booked',
        'starts_at' => now()->addDays(2)->setTime(15, 0)->modify($day), 'ends_at' => now()->addDays(2)->setTime(15, 30)->modify($day), 'manage_token' => ManageToken::generate()]));
    [$here, $there] = [$book('+0 day'), $book('+1 day')];
    // Lo que le llegó al agendar trae el enlace de esa cita: ese navegador ya la puede abrir.
    ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => $chat->channel_account_id, 'conversation_id' => $chat->id, 'channel' => 'web', 'provider' => 'web',
        'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'payload' => ['type' => 'text', 'text' => 'Tu cita quedó. Para cambiarla: https://growth.test/citas/'.$here->manage_token]]));

    $ai->callTool('my_appointments', [])->callTool('cancel_appointment', ['appointment_id' => $here->publicId()])->reply('Tu cita de Corte es el jueves a las 3:00 p. m. ¿Confirmas que la cancelamos?');
    checkSay($this, '¿Cuándo es mi cita?', $token)->assertCreated()->assertJsonPath('check', null);
    $turn = wciTurn($this);
    expect(array_column(wciOut($turn)['appointments'], 'appointment_id'))->toBe([$here->publicId()])->and(wciOut($turn, 1))->toMatchArray(['service' => 'Corte']);

    $ai->callTool('reschedule_appointment', ['appointment_id' => $there->publicId(), 'date' => null, 'part_of_day' => null])->reply('Para moverla, comprueba que eres tú en la tarjeta.');
    checkSay($this, 'Quiero mover la otra', $token)->assertCreated()->assertJsonPath('check.step', 'to');
    expect(wciOut(wciTurn($this)))->toMatchArray(['needs_identity' => true]);
});

it('cancelar un pedido por la web: solo ya comprobado, y con la confirmación de siempre', function () {
    wciOrder($this, $this->ana, '1045', ['is_paid' => false, 'is_cod' => true]);
    $this->site->forceFill(['plugin_version' => '0.1.30'])->save();
    $ai = FakeAiGateway::install()->callTool('request_order_change', ['order_number' => '1045', 'change' => 'cancel', 'address_1' => null, 'address_2' => null, 'city' => null, 'state' => null])
        ->reply('Para cancelarlo, comprueba que eres tú en la tarjeta.');
    $token = checkSay($this, 'Cancela mi pedido 1045')->assertCreated()->assertJsonPath('check.step', 'to')->json('chat_token');
    expect(wciOut(wciTurn($this)))->toMatchArray(['needs_identity' => true]);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $this->travel(20)->seconds();
    $ai->callTool('request_order_change', ['order_number' => '1045', 'change' => 'cancel', 'address_1' => null, 'address_2' => null, 'city' => null, 'state' => null])->reply('Te envié la confirmación con dos botones.');
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    expect(wciOut(wciTurn($this)))->toMatchArray(['asked' => true, 'order_number' => '1045']);
    $question = collect(checkPoll($this, $mine)->json('messages'))->first(fn ($m) => ! empty($m['options']));
    expect($question['text'])->toContain('1045')->and($question['options'])->toHaveCount(2);
});

it('si una persona tomó el chat mientras esperaba el código, contesta ella y queda avisada', function () {
    $ai = FakeAiGateway::install();
    $token = wciProves($this, $ai);
    $chat = checkChat($this, $token);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/take")->assertOk();
    $calls = count($ai->requests);

    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    $chat = checkChat($this, $mine);
    expect($ai->requests)->toHaveCount($calls)->and($chat->awaiting_since)->not->toBeNull()->and($chat->assignee_id)->toBe($this->owner->id)->and($chat->ai_hold)->toBe('team');
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'conversation.identity_verified')->sole());
    expect($notice->title)->toBe('Ana ya comprobó quién es')->and($notice->url)->toContain($chat->publicId());
});

it('con la IA apagada, un asesor lo pide y se entera cuando lo comprueba', function () {
    ($this->in)(fn () => AgentSettings::query()->update(['enabled' => false]));
    $ai = FakeAiGateway::install();
    $token = checkAsked($this);
    ($this->in)(fn () => WebChatCheck::query()->update(['asked_by' => 'team', 'asked_user_id' => $this->owner->id]));
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    expect(collect($ai->requests)->filter(fn ($r) => $r['request']->feature === 'sales_agent'))->toHaveCount(0)->and(checkChat($this, $mine)->awaiting_since)->not->toBeNull()
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'conversation.identity_verified')->count()))->toBe(1);
});

it('si la IA no puede contestar después de comprobarlo, el chat le queda a una persona con lo que falta', function () {
    $ai = FakeAiGateway::install();
    $token = wciProves($this, $ai);
    $ai->failWith('budget');
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    $chat = checkChat($this, $mine);
    $handoff = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'handoff')->sole());
    expect($handoff->data['reason'])->toBe('identity_answer')->and($chat->ai_hold)->toBe('handoff');
});

it('sin por dónde mandar el código, o pasados los topes, no da datos: sigue una persona', function () {
    $ai = FakeAiGateway::install();
    config(['mail.default' => 'log']);
    app('mail.manager')->forgetMailers();
    $ai->callTool('get_order_status', ['order_number' => '1045'])->reply('Por aquí no te lo puedo dar sin comprobar que eres tú. Una persona del equipo te ayuda.');
    checkSay($this, 'Mi pedido es el 1045 y mi correo ana@correo.co')->assertCreated()->assertJsonPath('check', null);
    expect(wciOut(wciTurn($this)))->toMatchArray(['needs_identity' => true])->and(wciOut(wciTurn($this))['message'])->toContain('handoff_to_human')->and($this->asked)->toBe([]);
});

it('en una sugerencia para el asesor no abre la tarjeta: le dice que la pida', function () {
    ($this->in)(fn () => AgentSettings::query()->update(['default_mode' => 'assist']));
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '1045'])->reply('Para darte ese dato necesito comprobar que eres tú.');
    checkSay($this, '¿Dónde va mi pedido 1045?')->assertCreated()->assertJsonPath('check', null);
    expect(wciOut(wciTurn($this))['message'])->toContain('Acciones')->and($this->asked)->toBe([])->and(($this->in)(fn () => WebChatCheck::query()->count()))->toBe(0);
});

it('en un sitio con el plugin de antes, el agente le pide que lo escriba en el chat', function () {
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '1045'])->reply('Escribe aquí tu correo y te llega un código.');
    checkSay($this, '¿Dónde va mi pedido 1045?', null, ['v' => 4])->assertCreated();
    expect(wciOut(wciTurn($this))['message'])->toContain('escriba aquí')->not->toContain('tarjeta');
});

it('el código escrito en el mensaje también sirve: contesta lo que había preguntado y a la IA no le llega nada de eso', function (int $v) {
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '1045'])->reply('Escribe tu correo y te llega un código para comprobar que eres tú.');
    $token = checkSay($this, '¿Dónde va mi pedido 1045?', null, ['v' => $v])->assertCreated()->json('chat_token');
    $token = checkSay($this, 'ana@correo.co', $token, ['v' => $v])->assertCreated()->json('chat_token');
    $this->travel(20)->seconds();
    $code = checkLastCode();
    $ai->callTool('get_order_status', ['order_number' => '1045'])->reply('Ana, tu pedido 1045 está en preparación.');
    $mine = checkSay($this, 'Es '.$code, $token, ['v' => $v])->assertCreated()->assertJsonPath('message.text', 'Es ••••••')->json('chat_token');

    $seen = wciSees($this, $mine);
    expect(end($seen))->toBe('Ana, tu pedido 1045 está en preparación.')->and(json_encode($seen))->not->toContain($code)->and($ai->pending())->toBe(0)
        ->and(collect($ai->requests)->filter(fn ($r) => $r['request']->feature === 'sales_agent'))->toHaveCount(2);
    $said = json_encode(collect($ai->requests)->map(fn ($r) => $r['request']->messages)->all(), JSON_UNESCAPED_UNICODE);
    expect($said)->not->toContain($code)->not->toContain('••••••')->not->toContain('ana@correo.co');
})->with(['con la tarjeta' => 5, 'con un plugin de antes' => 4]);

it('un código equivocado mientras la IA prepara otra respuesta no la deja sin salir', function () {
    $ai = FakeAiGateway::install();
    $token = wciProves($this, $ai);
    $ai->during(fn () => checkSay($this, '000000', $token)->assertCreated())->reply('Sí, enviamos a toda Colombia.');
    checkSay($this, '¿Y hacen envíos a Pasto?', $token)->assertCreated();
    $seen = wciSees($this, $token);
    expect($seen)->toContain('Sí, enviamos a toda Colombia.')->and(wciTurn($this)->status)->toBe('replied');
});

it('si con el código o el correo pide algo más, eso también se contesta', function () {
    bookingHours($this->ws);
    bookingService($this->ws);
    $ai = FakeAiGateway::install()->callTool('my_appointments', [])->reply('Para ver tu cita, comprueba que eres tú en la tarjeta de abajo.');
    $token = checkSay($this, '¿Cuándo es mi cita?')->assertCreated()->json('chat_token');
    // Con el correo: sale el código y el agente atiende lo que pidió.
    $ai->callTool('my_appointments', [])->reply('Te llegó un código: escríbelo en la tarjeta y la revisamos.');
    checkSay($this, 'ana@correo.co quiero cancelarla', $token)->assertCreated()->assertJsonPath('check.step', 'code');
    $this->travel(20)->seconds();
    // Con el código: un solo mensaje de vuelta, con lo nuevo a la vista de la IA.
    $ai->reply('Ana, no tienes citas pendientes por cancelar.');
    $mine = checkSay($this, checkLastCode().' cancélala de una vez', $token)->assertCreated()->json('chat_token');
    $said = json_encode(end($ai->requests)['request']->messages, JSON_UNESCAPED_UNICODE);
    $seen = wciSees($this, $mine);
    expect($said)->toContain('•••••• cancélala de una vez')->and(array_slice($seen, -2))->toBe(['•••••• cancélala de una vez', 'Ana, no tienes citas pendientes por cancelar.'])->and($ai->pending())->toBe(0);
});

/** @param  array<string, mixed>  $overrides */
function wciAction($test, array $overrides = []): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->create($overrides + [
        'workspace_id' => $test->ws->id, 'key' => 'mi_plan', 'name' => 'Consultar el plan', 'kind' => 'read', 'when' => 'Cuando pregunte por su plan.', 'fields' => [],
        'request' => ['method' => 'GET', 'url' => 'https://erp.test/planes?correo={{contacto.correo}}', 'headers' => [], 'body' => null],
        'response_fields' => [['path' => 'plan', 'label' => 'plan']], 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0,
    ]));
}

/** Un chat que ya era de Ana cuando el negocio prendió «Comprobar quién es»: escribió con su cuenta de la tienda abierta. */
function wciOldChat($test, FakeAiGateway $ai): string
{
    checkSwitch($test, $test->widget, false);
    $test->travel(1)->minutes();
    $ai->reply('¡Hola, Ana!');
    $token = checkSay($test, 'Hola', null, ['user_token' => checkSession($test, $test->ana)])->assertCreated()->json('chat_token');
    expect(checkChat($test, $token)->contact_id)->toBe($test->ana->id);
    checkSwitch($test, $test->widget, true);

    return $token;
}

it('las acciones propias preguntan por la misma regla: lo que consulta con la ficha y lo que marcó el negocio esperan el código', function () {
    $erp = [];
    Http::fake(['erp.test/*' => function (HttpRequest $request) use (&$erp) {
        $erp[] = $request->url();

        return Http::response(['plan' => 'Oro', 'precio' => 90000]);
    }]);
    wciAction($this);
    wciAction($this, ['key' => 'horario_clase', 'name' => 'Consultar la clase', 'request' => ['method' => 'GET', 'url' => 'https://erp.test/clase', 'headers' => [], 'body' => null]]);
    wciAction($this, ['key' => 'precio', 'name' => 'Consultar un precio', 'request' => ['method' => 'GET', 'url' => 'https://erp.test/precios', 'headers' => [], 'body' => null]]);
    $variants = $this->actingAs($this->owner)->getJson("{$this->api}/onsite/widgets/{$this->widget}")->json('variants');
    $variants[0]['content']['verify_actions'] = ['horario_clase'];
    $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$this->widget}", ['variants' => $variants])->assertOk()->assertJsonPath('variants.0.content.verify_actions', ['horario_clase']);

    $ai = FakeAiGateway::install()->callTool('action_mi_plan', [])->callTool('action_horario_clase', [])->callTool('action_precio', [])->reply('Comprueba que eres tú en la tarjeta y te cuento.');
    $token = checkSay($this, '¿Qué plan tengo?')->assertCreated()->assertJsonPath('check.step', 'to')->json('chat_token');
    $turn = wciTurn($this);
    expect(wciOut($turn))->toMatchArray(['needs_identity' => true])->and(wciOut($turn, 1))->toMatchArray(['needs_identity' => true])->and(wciOut($turn, 2))->toMatchArray(['ok' => true])
        ->and($erp)->toBe(['https://erp.test/precios'])
        // «En qué se basó»: no consultó el plan ni la clase, le pidió comprobar quién es (una sola vez en la lista).
        ->and(array_map(fn (array $i): array => array_intersect_key($i, ['kind' => 1, 'state' => 1]), $turn->basis['items']))->toBe([['kind' => 'identity', 'state' => 'missing'], ['kind' => 'system', 'state' => 'ok']]);

    // Ya comprobado, consulta con el correo de ella.
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $this->travel(20)->seconds();
    $ai->callTool('action_mi_plan', [])->reply('Ana, tienes el plan Oro.');
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk();
    expect(wciOut(wciTurn($this)))->toMatchArray(['ok' => true])->and(end($erp))->toBe('https://erp.test/planes?correo=ana%40correo.co');
});

it('una acción que cambia algo con la ficha de otra persona espera el código, y su resumen no la muestra', function () {
    ($this->in)(fn () => $this->ana->forceFill(['phone' => '+573001112233'])->save()); // sin índice: que no dependa de eso
    wciAction($this, ['key' => 'cancelar_plan', 'name' => 'Cancelar el plan', 'kind' => 'write', 'request' => ['method' => 'POST', 'url' => 'https://erp.test/cancelar', 'headers' => [], 'body' => '{"tel": "{{contacto.telefono}}"}'],
        'confirm_template' => 'Voy a cancelar el plan de {{contacto.nombre}}, {{contacto.telefono}}. ¿Confirmas?']);
    $ai = FakeAiGateway::install();
    $token = wciOldChat($this, $ai);
    $ai->callTool('action_cancelar_plan', [])->reply('Comprueba que eres tú en la tarjeta de abajo.');
    checkSay($this, 'Cancela mi plan', $token)->assertCreated()->assertJsonPath('check.step', 'to');
    expect(wciOut(wciTurn($this)))->toMatchArray(['needs_identity' => true])->and(json_encode(checkPoll($this, $token)->json()))->not->toContain('3001112233');
});

it('quien deja sus datos en ese mismo chat no tiene que comprobarlos para lo que no es consultar lo de alguien', function () {
    wciAction($this, ['key' => 'pedir_llamada', 'name' => 'Pedir una llamada', 'kind' => 'write', 'request' => ['method' => 'POST', 'url' => 'https://erp.test/llamadas', 'headers' => [], 'body' => '{"tel": "{{contacto.telefono}}"}'],
        'confirm_template' => 'Te llamamos al {{contacto.telefono}}. ¿Confirmas?']);
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿A qué número te llamamos?');
    $token = checkSay($this, 'Quiero que me llamen')->assertCreated()->json('chat_token');
    checkPost($this, 'chat/contact', ['chat_token' => $token, 'aid' => 'aid-visita-0001', 'name' => 'Marta Gómez', 'phone' => '3109998877'])->assertOk();
    ($this->in)(fn () => ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => checkChat($this, $token)->contact_id, 'facts' => [['key' => 'hora', 'text' => 'Prefiere en la tarde']], 'pending' => null]));

    $ai->callTool('action_pedir_llamada', [])->reply('Toca «Sí, confirmar» y te llamamos.');
    checkSay($this, 'Ya te lo dejé', $token)->assertCreated()->assertJsonPath('check', null);
    $request = collect($ai->requests)->filter(fn ($r) => $r['request']->feature === 'sales_agent')->last();
    expect(wciOut(wciTurn($this)))->toMatchArray(['needs_confirmation' => true, 'summary' => 'Te llamamos al +573109998877. ¿Confirmas?'])
        ->and(json_encode($request['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('La persona se llama Marta.')->toContain('Prefiere en la tarde');

    // Consultar con ese teléfono sigue pidiendo el código: cualquiera pudo escribir el de otro.
    wciAction($this, ['request' => ['method' => 'GET', 'url' => 'https://erp.test/planes?tel={{contacto.telefono}}', 'headers' => [], 'body' => null]]);
    $ai->callTool('action_mi_plan', [])->reply('Comprueba que eres tú en la tarjeta.');
    checkSay($this, '¿Y qué plan tengo?', $token)->assertCreated()->assertJsonPath('check.step', 'to');

    // Días después, en ese navegador puede haber otra persona.
    $this->travel(2)->days();
    $ai->callTool('action_pedir_llamada', [])->reply('Comprueba que eres tú en la tarjeta.');
    checkSay($this, 'Hola, llámenme otra vez', $token)->assertCreated();
    expect(wciOut(wciTurn($this)))->toMatchArray(['needs_identity' => true]);
});

it('una app conectada y una hoja dicen lo que toman de la ficha: consultar con el correo de alguien espera el código', function () {
    $app = fn (string $key, array $fill, string $kind = 'read'): AgentAction => wciAction($this, ['key' => $key, 'type' => 'mcp', 'kind' => $kind,
        'request' => ['tool' => 'buscar', 'app' => ['name' => 'Otra app'], 'seen' => ['fields' => []], 'fill' => $fill]]);
    $sheet = function (string $key, array $columns, array $more = []): AgentAction {
        $action = wciAction($this, $more + ['key' => $key, 'type' => 'sheet_append', 'kind' => 'write', 'request' => [], 'response_fields' => []]);
        ($this->in)(fn () => SheetLink::query()->create(['workspace_id' => $this->ws->id, 'use' => 'append', 'subject' => 'action', 'subject_id' => $action->id, 'file_id' => 'f1', 'file_name' => 'Pedidos', 'tab_id' => 0,
            'tab_name' => 'Hoja 1', 'options' => ['header_row' => 0], 'columns' => array_map(fn (string $source): array => ['title' => $source, 'n' => 1, 'of' => 1, 'source' => $source], $columns)]));

        return $action;
    };
    $takes = fn (AgentAction $a): array => ($this->in)(fn () => app(ActionRunners::class)->for($a)->takesFromProfile($a));
    $always = fn (AgentAction $a): bool => ($this->in)(fn () => app(PersonalActions::class)->always($a));

    // La app recibe el correo de la ficha: lo que devuelve es de esa persona. Con un dato fijo o solo el nombre, no.
    expect($takes($app('a1', ['email' => ['from' => 'email'], 'plan' => ['from' => 'fixed', 'value' => 'oro']])))->toBe(['email'])
        ->and($always($app('a2', ['tel' => ['from' => 'phone']])))->toBeTrue()
        ->and($always($app('a3', ['nombre' => ['from' => 'name']])))->toBeFalse()
        ->and($always($app('a4', ['plan' => ['from' => 'fixed', 'value' => 'oro']])))->toBeFalse()
        ->and($always($app('a5', ['tel' => ['from' => 'phone']], 'write')))->toBeFalse();
    // La hoja: las columnas que llena con su ficha y lo que nombran sus textos.
    expect($takes($sheet('h1', ['date', 'name', 'phone', 'field:producto'])))->toBe(['phone', 'name'])
        ->and($takes($sheet('h2', ['date', 'field:producto'], ['confirm_template' => 'Lo anoto para {{contacto.correo}}. ¿Confirmas?'])))->toBe(['email'])
        ->and($takes($sheet('h3', ['date', 'field:producto'])))->toBe([]);
});

it('una app conectada no contesta con lo de la ficha hasta que la persona comprueba quién es', function () {
    wciAction($this, ['key' => 'reserva', 'name' => 'Consultar la reserva', 'type' => 'mcp', 'request' => ['tool' => 'buscar', 'app' => ['name' => 'Otra app'], 'seen' => ['fields' => []], 'fill' => ['email' => ['from' => 'email']]]]);
    $ai = FakeAiGateway::install();
    $token = wciOldChat($this, $ai);
    $ai->callTool('action_reserva', [])->reply('Comprueba que eres tú en la tarjeta de abajo.');
    checkSay($this, '¿Qué reserva tengo?', $token)->assertCreated()->assertJsonPath('check.step', 'to');
    expect(wciOut(wciTurn($this)))->toMatchArray(['needs_identity' => true])->and(json_encode(wciTurn($this)->tool_calls))->not->toContain('ana@correo.co');
});

it('si a una acción se le olvida decir que toma algo de la ficha, no lo recibe', function () {
    $action = wciAction($this, ['kind' => 'write']);
    $chat = checkChat($this, checkAsked($this));
    $vars = fn (bool $profile): array => array_slice(($this->in)(fn () => ActionCall::for($action, ['dia' => 'lunes'], $this->ana, $chat, profile: $profile))->vars, 0, 4);
    expect($vars(true))->toMatchArray(['dia' => 'lunes', 'contacto.nombre' => 'Ana', 'contacto.correo' => 'ana@correo.co'])->and($vars(false))->toMatchArray(['dia' => 'lunes', 'contacto.nombre' => '', 'contacto.correo' => '']);
});

it('la puerta solo cambia quién contesta: a la IA le llegan las mismas herramientas, dichas igual, salvo la de sus pedidos', function () {
    wciAction($this); // consulta con el correo de la ficha: la contesta la puerta
    FakeAiGateway::install()->reply('¡Hola!');
    $chat = checkChat($this, checkSay($this, 'Hola')->assertCreated()->json('chat_token'));
    $tools = fn (): array => ($this->in)(fn () => collect(app(AgentToolbox::class)->for(new AgentRun($this->ws, AgentSettings::current($this->ws->id), $this->site, $chat, $this->ana)))
        ->keyBy('name')->map(fn (AiTool $t): array => array_diff_key(get_object_vars($t), ['handler' => 1]))->all());
    $asks = $tools();
    checkSwitch($this, $this->widget, false);
    $this->travel(1)->minutes();
    $off = $tools();
    expect($asks['get_order_status']['description'])->toContain('solo los suyos')->and($off['get_order_status']['description'])->toContain('el correo o el teléfono con que se hizo');
    unset($asks['get_order_status'], $off['get_order_status']);
    expect(array_keys($off))->toContain('get_loyalty_balance', 'action_mi_plan')->and(array_intersect_key($asks, $off))->toEqual($off)
        ->and(array_values(array_diff(array_keys($asks), array_keys($off))))->toEqualCanonicalizing(['check_identity', 'request_order_change']);
});

it('cada herramienta del agente está en una de las dos listas: lo que es de alguien o lo de todos', function () {
    $names = [];
    foreach (['Domain/Intelligence/Ai/Agent/Tools', 'Domain/Intelligence/Ai/Agent/Support', 'Domain/Intelligence/Ai/Agent/Products', 'Domain/Bookings/Chat', 'Domain/Quotes/Chat', 'Domain/SalesQuotes/Chat', 'Domain/Cases/Chat', 'Domain/Services/Leads/Qualification'] as $folder) {
        foreach (Finder::create()->files()->in(app_path($folder))->name('*.php') as $file) {
            $code = $file->getContents();
            preg_match_all('/new AiTool\(\s*(?:\'([a-z_]+)\'|(\w+)::([A-Z_]+))/', $code, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                $own = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $folder.'/'.$file->getRelativePathname());
                $class = $hit[1] !== '' || $hit[2] === 'self' || preg_match('/^use ([\w\\\\]+\\\\'.$hit[2].');$/m', $code, $use) !== 1 ? $own : $use[1];
                $names[] = $hit[1] !== '' ? $hit[1] : constant($class.'::'.$hit[3]);
            }
        }
    }
    $names = array_values(array_unique($names));
    expect(count($names))->toBeGreaterThan(30)
        ->and(array_values(array_diff($names, IdentityGate::PERSONAL, IdentityGate::OPEN)))->toBe([], 'Una herramienta nueva va en IdentityGate::PERSONAL (da o cambia lo de una persona) o en IdentityGate::OPEN.')
        ->and(array_values(array_diff([...IdentityGate::PERSONAL, ...IdentityGate::OPEN], $names)))->toBe([])->and(array_intersect(IdentityGate::PERSONAL, IdentityGate::OPEN))->toBe([]);
});
