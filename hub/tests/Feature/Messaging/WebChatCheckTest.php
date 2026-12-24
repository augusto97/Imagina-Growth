<?php

use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/WebChatCheckFixtures.php';

/*
 * Comprobar quién es en el chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6, docs/diseno/chat-web.md §12): la tarjeta pide
 * su correo o su WhatsApp, le llega un código y el chat pasa a ser suyo en ese navegador. Al navegador siempre se le contesta lo mismo.
 */

beforeEach(fn () => checkSetUp($this));

it('escribe su correo, le llega un código y el chat pasa a ser suyo en ese navegador', function () {
    $token = checkAsked($this);
    expect(checkPoll($this, $token)->json('check'))->toBe(['step' => 'to', 'via' => ['email']]);

    $sent = checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => ' Ana@Correo.co ', 'aid' => 'aid-visita-0001'])->assertOk();
    expect($sent->json())->toBe(['ok' => true, 'check' => ['step' => 'code', 'channel' => 'email', 'to' => 'a•••@correo.co', 'left' => 5, 'expires_in' => 600, 'resend_in' => 30, 'via' => ['email']]])
        ->and($sent->headers->get('Cache-Control'))->toContain('no-store');

    // El correo: de servicio, a nombre del negocio, con el código que no queda guardado en ninguna parte.
    $mail = checkMails()[0];
    expect($mail['to'])->toBe('ana@correo.co')->and($mail['code'])->toMatch('/^\d{6}$/')->and($mail['html'])->toContain($mail['code'])->and($mail['subject'])->toBe('Tu código para el chat de Casa Lila');
    $message = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect($message->kind)->toBe(MessageKind::Authentication)->and($message->status)->toBe('sent')->and($message->contact_id)->toBe($this->ana->id)->and($message->conversation_id)->toBeNull()
        ->and(json_encode($message->payload, JSON_UNESCAPED_UNICODE))->toContain(SecretText::MASK)->not->toContain($mail['code'])
        ->and(SecretText::open($this->ws->id, $message->id))->toBeNull()
        ->and(json_encode(($this->in)(fn () => WebChatCheck::query()->get()->makeVisible('code_hash')->toArray())))->not->toContain($mail['code'])->not->toContain('ana@correo.co');

    $done = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => substr($mail['code'], 0, 3).' '.substr($mail['code'], 3), 'aid' => 'aid-visita-0001'])->assertOk();
    expect($done->json('check.step'))->toBe('done')->and($done->json('check.to'))->toBe('a•••@correo.co')->and(CarbonImmutable::parse($done->json('check.until'))->equalTo(now()->addDay()))->toBeTrue();

    // Con el token nuevo ve lo que escribió; el de antes ya no abre ese chat.
    $mine = $done->json('chat_token');
    expect(collect(checkPoll($this, $mine)->assertOk()->json('messages'))->pluck('text')->all())->toBe(['¿Dónde va mi pedido 1045?'])
        ->and(checkChat($this, $mine)->contact_id)->toBe($this->ana->id);
    checkPoll($this, $token)->assertStatus(401);
    checkSay($this, 'Hola', $token)->assertStatus(401);

    // El equipo lo ve en el chat, sin el correo completo.
    $events = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'identity_check')->orderBy('id')->get()->map(fn ($e) => [$e->actor, $e->data])->all());
    expect($events)->toBe([['ai', ['state' => 'asked']], ['contact', ['state' => 'verified', 'channel' => 'email', 'to' => 'a•••@correo.co']]]);
});

it('un correo que no es de nadie recibe la misma respuesta, no se le manda nada y ningún código sirve', function () {
    $token = checkAsked($this);
    $other = checkAsked($this, 'aid-visita-0002');
    $known = checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk()->json();
    $unknown = checkPost($this, 'chat/check', ['chat_token' => $other, 'to' => 'ada@correo.co'])->assertOk()->json();
    expect($unknown)->toBe($known)->and(array_column(checkMails(), 'to'))->toBe(['ana@correo.co']);

    // Probar códigos tampoco lo dice.
    $wrong = checkLastCode() === '000000' ? '111111' : '000000';
    $a = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $wrong])->assertStatus(422)->json();
    $b = checkPost($this, 'chat/check/code', ['chat_token' => $other, 'code' => $wrong])->assertStatus(422)->json();
    expect($a)->toBe($b)->and($a['error'])->toBe('wrong_code')->and($a['message'])->toBe('Ese código no es. Te quedan 4 intentos.')->and($a['check']['left'])->toBe(4);

    // Al equipo sí se le dice, para que le ayude.
    $row = ($this->in)(fn () => WebChatCheck::query()->where('conversation_id', checkChat($this, $other)->id)->sole());
    expect($row->contact_id)->toBeNull()->and($row->send_error)->toBe('nobody')->and($row->code_hash)->not->toBeNull()
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $row->conversation_id)->where('kind', 'identity_check')->latest('id')->first()->data))
        ->toBe(['state' => 'unsent', 'channel' => 'email', 'to' => 'a•••@correo.co', 'reason' => 'nobody']);
});

it('sin que se lo pidan, el chat no manda códigos; tampoco con «Comprobar quién es» apagado', function () {
    $token = checkSay($this, 'Hola')->assertCreated()->json('chat_token');
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertStatus(409)->assertJsonPath('error', 'not_asked')->assertJsonPath('check', null);
    checkPost($this, 'chat/check', ['chat_token' => 'basura', 'to' => 'ana@correo.co'])->assertStatus(401);
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => '123456'])->assertStatus(422);
    expect(checkMails())->toBe([]);

    checkSwitch($this, $this->widget, false);
    $asked = checkAsked($this, 'aid-visita-0003');
    checkPost($this, 'chat/check', ['chat_token' => $asked, 'to' => 'ana@correo.co'])->assertStatus(409);
    expect(checkPoll($this, $asked)->json('check'))->toBeNull()->and(checkMails())->toBe([])
        ->and(($this->in)(fn () => ChatIdentity::asks(checkChat($this, $asked))))->toBeFalse();
});

it('cinco intentos por código, y ni el bueno sirve después', function () {
    $token = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $good = checkLastCode();
    $wrong = $good === '000000' ? '111111' : '000000';
    foreach (['Te quedan 4 intentos', 'Te quedan 3 intentos', 'Te quedan 2 intentos', 'Te queda un intento', 'ya no sirve'] as $text) {
        expect(checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $wrong])->assertStatus(422)->json('message'))->toContain($text);
    }
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $good])->assertStatus(422)->assertJsonPath('error', 'wrong_code')->assertJsonPath('check.left', 0)->assertJsonPath('check.expires_in', 0);
    expect(checkChat($this, $token)->contact_id)->not->toBe($this->ana->id);

    // Lo que no son seis números no cuenta como intento.
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => 'abc'])->assertStatus(422)->assertJsonPath('error', 'invalid_code');

    // Pide otro y ese sí.
    $this->travel(31)->seconds();
    checkPost($this, 'chat/check', ['chat_token' => $token, 'again' => true])->assertOk()->assertJsonPath('check.to', 'a•••@correo.co')->assertJsonPath('check.left', 5);
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk();
});

it('el código vence a los diez minutos, sirve una vez y solo en el chat que lo pidió', function () {
    $token = checkAsked($this);
    $other = checkAsked($this, 'aid-visita-0002');
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $code = checkLastCode();
    checkPost($this, 'chat/check', ['chat_token' => $other, 'to' => 'nadie@correo.co'])->assertOk();
    checkPost($this, 'chat/check/code', ['chat_token' => $other, 'code' => $code])->assertStatus(422);

    $this->travel(601)->seconds();
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $code])->assertStatus(422)->assertJsonPath('message', 'Ese código ya no sirve. Pide otro.');

    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $second = checkLastCode();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $second])->assertOk()->json('chat_token');
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $second])->assertStatus(401);
    checkPost($this, 'chat/check/code', ['chat_token' => $mine, 'code' => $second])->assertStatus(422);
});

it('si la respuesta se pierde, el navegador repite el mismo envío y sigue donde iba', function () {
    $token = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $body = ['chat_token' => $token, 'code' => checkLastCode(), 'client_id' => 'k-0001-abcdef'];
    checkPost($this, 'chat/check/code', $body)->assertOk();
    $again = checkPost($this, 'chat/check/code', $body)->assertOk()->json();
    expect($again['check']['step'])->toBe('done')->and(checkChat($this, $again['chat_token'])->contact_id)->toBe($this->ana->id);
    checkPost($this, 'chat/check/code', ['client_id' => 'k-0002-abcdef'] + $body)->assertStatus(401);
});

it('los topes no dejan molestar a nadie: por chat, por correo, por red y por negocio', function () {
    $token = checkAsked($this);
    // Uno cada 30 segundos.
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $soon = checkPost($this, 'chat/check', ['chat_token' => $token, 'again' => true])->assertStatus(429);
    expect($soon->json('error'))->toBe('rate_limited')->and($soon->json('retry_after'))->toBeLessThanOrEqual(30)->and($soon->json('check.step'))->toBe('code')->and($soon->headers->get('Retry-After'))->toBe((string) $soon->json('retry_after'));
    // Tres por hora en un chat, sean del correo que sean.
    foreach (['luis@correo.co', 'eva@correo.co'] as $to) {
        $this->travel(31)->seconds();
        checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => $to])->assertOk();
    }
    $this->travel(31)->seconds();
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertStatus(429);
    // Tres por hora al mismo correo, desde los chats que sean.
    foreach (['b', 'c'] as $n) {
        checkPost($this, 'chat/check', ['chat_token' => checkAsked($this, 'aid-visita-000'.$n), 'to' => 'ana@correo.co'])->assertOk();
    }
    $last = checkAsked($this, 'aid-visita-000d');
    checkPost($this, 'chat/check', ['chat_token' => $last, 'to' => 'ana@correo.co'])->assertStatus(429);
    expect(array_count_values(array_column(checkMails(), 'to')))->toBe(['ana@correo.co' => 3]);
    // Por red y por negocio.
    config(['igr-public.chat_check.per_network_per_hour' => 6]);
    checkPost($this, 'chat/check', ['chat_token' => $last, 'to' => 'otra@correo.co'])->assertOk();
    checkPost($this, 'chat/check', ['chat_token' => checkAsked($this, 'aid-visita-000e'), 'to' => 'mas@correo.co'])->assertStatus(429);
    config(['igr-public.chat_check.per_workspace_per_hour' => 6]);
    checkPost($this, 'chat/check', ['chat_token' => checkAsked($this, 'aid-visita-000f'), 'to' => 'mas@correo.co'], '190.24.1.9')->assertStatus(429);
});

it('no se puede adivinar por fuerza abriendo chats: los códigos probados se cuentan por red', function () {
    config(['igr-public.chat_check.tries_per_network_per_hour' => 7]);
    foreach (range(1, 2) as $n) {
        $token = checkAsked($this, 'aid-fuerza-000'.$n);
        checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
        $wrong = checkLastCode() === '000000' ? '111111' : '000000';
        $codes = array_map(fn () => checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $wrong])->status(), range(1, 4));
    }
    expect($codes)->toBe([422, 422, 422, 429]);
});

it('dos chats con el mismo correo: cada código abre el suyo y al final es un solo chat de la persona', function () {
    $one = checkAsked($this, 'aid-computador-1', '¿Dónde va mi pedido 1045?');
    $two = checkAsked($this, 'aid-celular-0001', '¿A qué hora es mi cita?');
    checkPost($this, 'chat/check', ['chat_token' => $one, 'to' => 'ana@correo.co'])->assertOk();
    $first = checkLastCode();
    checkPost($this, 'chat/check', ['chat_token' => $two, 'to' => 'ana@correo.co'])->assertOk();
    $second = checkLastCode();
    if ($first !== $second) {
        checkPost($this, 'chat/check/code', ['chat_token' => $two, 'code' => $first])->assertStatus(422);
    }
    $pc = checkPost($this, 'chat/check/code', ['chat_token' => $one, 'code' => $first])->assertOk()->json('chat_token');
    $phone = checkPost($this, 'chat/check/code', ['chat_token' => $two, 'code' => $second])->assertOk()->json('chat_token');

    // Un solo chat de Ana en este sitio, y los dos navegadores siguen en él, cada uno desde lo que escribió.
    expect(checkChat($this, $pc)->id)->toBe(checkChat($this, $phone)->id)
        ->and(($this->in)(fn () => Conversation::query()->where('contact_id', $this->ana->id)->count()))->toBe(1)
        ->and(collect(checkPoll($this, $phone)->assertOk()->json('messages'))->pluck('text')->all())->toBe(['¿A qué hora es mi cita?'])
        ->and(collect(checkPoll($this, $pc)->assertOk()->json('messages'))->pluck('text')->all())->toBe(['¿Dónde va mi pedido 1045?', '¿A qué hora es mi cita?']);
});

it('lo de otro día se queda con el visitante: solo pasa lo que escribió en esta visita', function () {
    $token = checkSay($this, 'Hola, soy Pedro y busco una silla')->assertCreated()->json('chat_token');
    $was = checkChat($this, $token);
    $lead = ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $was->contact_id, 'stage' => 'new', 'origin' => 'manual']));
    $was->forceFill(['awaiting_since' => null, 'unread_count' => 0])->save(); // ya se le contestó

    $this->travel(3)->days();
    checkSay($this, '¿Dónde va mi pedido 1045?', $token)->assertCreated();
    ($this->in)(fn () => app(ChatChecks::class)->ask($this->ws->fresh(), $was->fresh()));
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');

    $chat = checkChat($this, $mine);
    expect($chat->id)->not->toBe($was->id)->and($chat->contact_id)->toBe($this->ana->id)->and($chat->status)->toBe('open')->and($chat->unread_count)->toBe(1)
        ->and(collect(checkPoll($this, $mine)->json('messages'))->pluck('text')->all())->toBe(['¿Dónde va mi pedido 1045?'])
        ->and($was->fresh()->contact_id)->not->toBe($this->ana->id)->and($was->fresh()->status)->toBe('closed')
        ->and($lead->fresh()->contact_id)->toBe($was->contact_id)
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $was->id)->get()->map(fn ($m) => $m->payload['text'])->all()))->toBe(['Hola, soy Pedro y busco una silla'])
        // En el chat de antes queda a dónde siguió, y al revés.
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $was->id)->where('kind', 'identity_check')->latest('id')->first()->data))->toBe(['state' => 'moved', 'chat' => $chat->publicId()]);
});

it('en el mismo computador entra otra persona: no ve lo de la anterior ni se le mezcla nada', function () {
    checkPerson($this, 'Beto', 'beto@correo.co');
    $token = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $ana = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');

    // «No soy yo»: ese navegador empieza otro chat, y lo de Ana queda como está.
    checkPost($this, 'chat/check/end', ['chat_token' => $ana, 'leave' => true])->assertOk()->assertJsonPath('check', null);
    checkPoll($this, $ana)->assertStatus(401);
    checkSay($this, 'Hola', $ana)->assertStatus(401);
    $beto = checkAsked($this, 'aid-visita-0001', '¿Cuándo es mi cita?');
    expect(checkChat($this, $beto)->contact_id)->not->toBe($this->ana->id);
    checkPost($this, 'chat/check', ['chat_token' => $beto, 'to' => 'beto@correo.co'])->assertOk();
    $his = checkPost($this, 'chat/check/code', ['chat_token' => $beto, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    expect(collect(checkPoll($this, $his)->json('messages'))->pluck('text')->all())->toBe(['¿Cuándo es mi cita?'])
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', checkChat($this, $token)->id)->count()))->toBe(1);
});

it('a las 24 horas se cierra en ese navegador: no lee ni escribe hasta que lo comprueba otra vez, y si es otra persona empieza en su chat', function () {
    $beto = checkPerson($this, 'Beto', 'beto@correo.co');
    $token = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    $chat = checkChat($this, $mine);

    $this->travel(25)->hours();
    $locked = checkPoll($this, $mine)->assertOk();
    expect($locked->json('messages'))->toBe([])->and($locked->json('check'))->toBe(['step' => 'locked', 'channel' => 'email', 'to' => 'a•••@correo.co', 'via' => ['email'], 'locked' => true]);
    checkSay($this, '¿Y ahora?', $mine)->assertStatus(401)->assertJsonPath('check.step', 'locked');
    // Un chat de antes (sin la tarjeta) empieza otro.
    checkSay($this, '¿Y ahora?', $mine, ['v' => 4])->assertStatus(401)->assertJsonMissingPath('check');
    expect(($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->count()))->toBe(1);

    // «Mandar código a a•••»: sin escribir el correo otra vez. Sigue viendo todo su chat.
    checkPost($this, 'chat/check', ['chat_token' => $mine, 'again' => true])->assertOk()->assertJsonPath('check.locked', true);
    $again = checkPost($this, 'chat/check/code', ['chat_token' => $mine, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    expect(collect(checkPoll($this, $again)->json('messages'))->pluck('text')->all())->toBe(['¿Dónde va mi pedido 1045?'])->and(checkChat($this, $again)->id)->toBe($chat->id);

    // Y si quien lo comprueba en ese navegador es otra persona, no ve nada de Ana.
    $this->travel(25)->hours();
    checkPost($this, 'chat/check', ['chat_token' => $again, 'to' => 'beto@correo.co'])->assertOk();
    $his = checkPost($this, 'chat/check/code', ['chat_token' => $again, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    expect(checkPoll($this, $his)->json('messages'))->toBe([])->and(checkChat($this, $his)->contact_id)->toBe($beto->id)->and($chat->fresh()->contact_id)->toBe($this->ana->id);
});

it('escrito en el mensaje también sirve: el código se tapa siempre y su chat de antes recibe la respuesta en un mensaje', function () {
    $token = checkAsked($this);
    // Su correo, en el mensaje. Un chat de antes (v 4) no muestra la tarjeta: se le contesta escribiendo.
    checkSay($this, 'mi correo es ana@correo.co', $token, ['v' => 4])->assertCreated()->assertJsonMissingPath('check');
    $code = checkLastCode();
    expect(collect(checkPoll($this, $token, 4)->json('messages'))->pluck('text')->last())->toBe('Si tenemos ese correo, te llegó un código de seis números. Escríbelo aquí: vence en 10 minutos.');

    // Uno equivocado y después el bueno, con espacio.
    $wrong = $code === '000000' ? '111111' : '000000';
    checkSay($this, $wrong, $token, ['v' => 4])->assertCreated();
    expect(collect(checkPoll($this, $token, 4)->json('messages'))->pluck('text')->last())->toBe('Ese código no es. Te quedan 4 intentos.');
    $done = checkSay($this, 'el código es '.substr($code, 0, 3).' '.substr($code, 3), $token, ['v' => 4])->assertCreated();
    $mine = $done->json('chat_token');
    expect($done->json('message.text'))->toBe('el código es '.SecretText::MASK)->and(checkChat($this, $mine)->contact_id)->toBe($this->ana->id);
    $shown = collect(checkPoll($this, $mine, 4)->json('messages'))->pluck('text');
    expect($shown->last())->toBe('Listo, ya comprobamos que eres tú.');

    // En la app no queda el código, y nada de esto es una conversación con la IA.
    $rows = ($this->in)(fn () => Message::query()->where('conversation_id', checkChat($this, $mine)->id)->where('direction', 'in')->orderBy('id')->get());
    expect(json_encode($rows->map(fn ($m) => $m->payload)->all(), JSON_UNESCAPED_UNICODE))->not->toContain($code)->not->toContain($wrong)
        ->and($rows->pluck('kind.value')->all())->toBe(['service', 'authentication', 'authentication', 'authentication']);
});

it('con la tarjeta a la vista, lo que escribe se resuelve ahí: sin mensajes de más, y un pedido de seis números sigue siendo un pedido', function () {
    $token = checkAsked($this);
    $sent = checkSay($this, 'ana@correo.co', $token)->assertCreated();
    expect($sent->json('check.step'))->toBe('code');
    $wrong = checkLastCode() === '000000' ? '111111' : '000000';
    $bad = checkSay($this, $wrong, $token)->assertCreated();
    expect($bad->json('check.error'))->toBe('Ese código no es. Te quedan 4 intentos.')->and($bad->json('message.text'))->toBe(SecretText::MASK)
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', checkChat($this, $token)->id)->where('direction', 'out')->count()))->toBe(0);
    // Con una pregunta, la contesta el agente y el número del pedido se ve.
    $order = checkLastCode() === '104512' ? '104513' : '104512';
    $question = checkSay($this, "¿Dónde va el pedido {$order}?", $token)->assertCreated();
    expect($question->json('message.text'))->toBe("¿Dónde va el pedido {$order}?")
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', checkChat($this, $token)->id)->latest('id')->first()->kind))->toBe(MessageKind::Service);
    // El código dentro de una pregunta también sirve, tapado, y la pregunta sigue su camino.
    $done = checkSay($this, 'Es '.checkLastCode().', ¿y cuándo llega mi pedido?', $token)->assertCreated();
    expect($done->json('check.step'))->toBe('done')->and($done->json('message.text'))->toBe('Es '.SecretText::MASK.', ¿y cuándo llega mi pedido?');
});

it('un correo en dos fichas: entra a la de siempre y el equipo ve que hay otra; no las une', function () {
    $other = checkPerson($this, 'Mamá de Ana', 'ana@correo.co');
    $token = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    expect(checkChat($this, $mine)->contact_id)->toBe($this->ana->id)->and($other->fresh()->merged_into_id)->toBeNull()
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'identity_check')->orderBy('id')->get()->map(fn ($e) => $e->data['state'])->all()))->toBe(['asked', 'shared', 'verified']);
});

it('sin correo pero con WhatsApp: con la plantilla aprobada le llega ahí; sin ella se le dice que por ahora solo al correo', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.C1']]])]);
    $luis = checkPerson($this, 'Luis', null, '+573001234567');
    $token = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => '300 123 4567'])->assertStatus(422)->assertJsonPath('message', 'Por ahora el código solo te puede llegar al correo. Escribe tu correo.');

    ($this->in)(function () {
        $wa = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'status' => 'active', 'quality_rating' => 'GREEN',
            'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000', 'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba']]);
        WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $wa->id, 'name' => 'codigo_de_comprobacion', 'language' => 'es', 'category' => 'AUTHENTICATION', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]]]]);
    });
    expect(checkPoll($this, $token)->json('check.via'))->toBe(['email', 'whatsapp']);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => '300 123 4567'])->assertOk()->assertJsonPath('check.to', '••• 4567')->assertJsonPath('check.channel', 'whatsapp');
    $request = collect(Http::recorded(fn ($r) => str_ends_with($r->url(), '/1111/messages')))->sole()[0];
    expect($request->data()['to'])->toContain('573001234567');
    $code = $request->data()['template']['components'][0]['parameters'][0]['text'];
    $mine = checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $code])->assertOk()->json('chat_token');
    expect(checkChat($this, $mine)->contact_id)->toBe($luis->id);
});

it('haber entrado con una cuenta de la tienda no basta: cualquiera abre una con el correo de otra persona', function () {
    // Ana ya conversó aquí; después alguien abre una cuenta con su correo y la tienda la manda: queda en el perfil de Ana.
    $hers = checkAsked($this, 'aid-ana-0001');
    checkPost($this, 'chat/check', ['chat_token' => $hers, 'to' => 'ana@correo.co'])->assertOk();
    $hers = checkPost($this, 'chat/check/code', ['chat_token' => $hers, 'code' => checkLastCode()])->assertOk()->json('chat_token');
    checkSay($this, 'Vivo en la calle 8', $hers)->assertCreated();
    ($this->in)(fn () => ContactIdentity::query()->insertOrIgnore(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'type' => 'customer_ref',
        'value' => $this->site->id.':wc:77', 'first_seen_at' => now(), 'last_seen_at' => now()]));
    $session = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => now()->addHours(2)->getTimestamp()]);

    $token = checkSay($this, '¿Dónde va mi pedido?', null, ['aid' => 'aid-otra-0001', 'user_token' => $session])->assertCreated()->json('chat_token');
    checkSay($this, 'Hola', $token, ['aid' => 'aid-otra-0001', 'user_token' => $session])->assertCreated();
    $chat = checkChat($this, $token);
    expect($chat->contact_id)->not->toBe($this->ana->id)->and(array_column(checkPoll($this, $token)->json('messages'), 'text'))->toBe(['¿Dónde va mi pedido?', 'Hola']);
    ($this->in)(function () use ($chat): void {
        expect(ChatIdentity::of($chat))->toBe(ChatIdentity::ASKS);
        // El equipo ve, una sola vez, con qué cuenta entró.
        expect(ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'identity_check')->get()->map->data->all())->toBe([['state' => 'account', 'contact' => $this->ana->publicId()]]);
    });

    // Con el interruptor apagado, la cuenta de la tienda sigue abriendo su chat, como antes.
    checkSwitch($this, $this->widget, false);
    $token = checkSay($this, 'Hola', null, ['aid' => 'aid-ana-0002', 'user_token' => $session])->assertCreated()->json('chat_token');
    expect(checkChat($this, $token)->contact_id)->toBe($this->ana->id)->and(array_column(checkPoll($this, $token)->assertOk()->json('messages'), 'text'))->toContain('Vivo en la calle 8', 'Hola');
});

it('«Ahora no» cierra la tarjeta y la conversación sigue; sin correo conectado no se ofrece', function () {
    $token = checkAsked($this);
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $code = checkLastCode();
    checkPost($this, 'chat/check/end', ['chat_token' => $token])->assertOk()->assertJsonPath('check', null);
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $code])->assertStatus(422);
    checkSay($this, '¿Tienen sillas?', $token)->assertCreated()->assertJsonPath('check', null);

    config(['mail.default' => 'log']);
    app('mail.manager')->forgetMailers();
    ($this->in)(fn () => expect(app(ChatChecks::class)->ask($this->ws->fresh(), checkChat($this, $token)))->toBeNull());
    expect(checkPoll($this, $token)->json('check'))->toBeNull();
});
