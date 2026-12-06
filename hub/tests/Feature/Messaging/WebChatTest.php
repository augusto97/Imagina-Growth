<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Sites\Models\Site;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Chat de la web (0.21.0, docs/diseno/chat-web.md §3, §4 y §6): el visitante escribe desde el sitio, el agente o el
 * equipo responden desde la bandeja y el navegador recoge las respuestas al consultar. Solo el `chat_token` deja leer
 * una conversación, nunca salen notas ni eventos del sistema y por la web solo van mensajes de servicio.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa(['name' => 'Laura Pérez']);
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.6'])->save();
    $this->key = $this->site->public_key;
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    // El clasificador de IA consumiría el guion del modelo: aquí, el de palabras.
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->widget = webChatWidget($this);
});

/** Crea y prende el widget del chat de la web por la API. */
function webChatWidget($test, array $patch = []): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    if ($patch !== []) {
        $test->actingAs($test->owner)->patchJson("{$test->api}/onsite/widgets/{$id}", $patch)->assertOk();
    }
    $test->actingAs($test->owner)->postJson("{$test->api}/onsite/widgets/{$id}/activate")->assertOk();

    return $id;
}

/** POST público con cuerpo JSON en text/plain, como lo manda el navegador. */
function webChatPost($test, string $path, array $body, string $ip = '181.50.2.1', ?string $key = null, string $origin = 'https://tienda.co'): TestResponse
{
    return $test->call('POST', '/p/'.($key ?? $test->key).'/'.$path, [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => $origin, 'REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ], json_encode($body));
}

/** Un mensaje del visitante con lo mínimo: el navegador, el widget y un client_id nuevo. */
function webChatSend($test, string $text, array $extra = [], string $ip = '181.50.2.1'): TestResponse
{
    return webChatPost($test, 'chat/messages', $extra + [
        'aid' => 'aid-visita-0001', 'widget_id' => $test->widget, 'chat_token' => null, 'user_token' => null,
        'client_id' => 'c-'.Str::lower((string) Str::ulid()), 'text' => $text,
    ], $ip);
}

/** GET de consulta del navegador. */
function webChatPoll($test, ?string $token, array $query = [], string $ip = '181.50.2.1', ?string $key = null): TestResponse
{
    $qs = http_build_query(array_filter(['t' => $token] + $query, fn ($v) => $v !== null));

    return $test->call('GET', '/p/'.($key ?? $test->key).'/chat/messages?'.$qs, [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => $ip]);
}

/** La respuesta del equipo desde la bandeja (despachador real: sale por el driver del chat de la web). */
function webChatReply($test, string $conversationPublicId, string $text): void
{
    $test->actingAs($test->owner)->postJson("{$test->api}/inbox/conversations/{$conversationPublicId}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $text])
        ->assertCreated();
}

function webChatConversation($test, string $token): Conversation
{
    $cnv = ChatToken::verify($test->site, $token)['cnv'];

    return ($test->in)(fn () => Conversation::query()->whereKey(substr($cnv, 4))->firstOrFail());
}

it('un visitante anónimo crea la conversación web y su contacto; el chat_token y el navegador la siguen', function () {
    $res = webChatSend($this, '  Hola, ¿tienen envío a Cali?  ', ['page' => ['url' => 'https://tienda.co/producto/x?email=ana@correo.co#top', 'title' => 'Producto X', 'type' => 'product', 'product_id' => '123']])
        ->assertCreated();
    expect($res->json('message.text'))->toBe('Hola, ¿tienen envío a Cali?')
        ->and($res->json('message.from'))->toBe('visitor')
        ->and($res->json('cursor'))->toBe($res->json('message.id'))
        ->and($res->headers->get('Cache-Control'))->toContain('no-store')
        ->and($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');

    $account = ($this->in)(fn () => ChannelAccount::query()->where('provider', 'web')->sole());
    $conversation = webChatConversation($this, $res->json('chat_token'));
    $contact = ($this->in)(fn () => Contact::query()->findOrFail($conversation->contact_id));
    $message = ($this->in)(fn () => Message::query()->where('conversation_id', $conversation->id)->sole());
    expect($account->channel)->toBe(Channel::Web)->and($account->external_id)->toBe($this->site->id)->and($account->identity)->toBe('tienda.co')
        ->and($conversation->channel_account_id)->toBe($account->id)
        ->and($contact->lifecycle_stage)->toBe('lead')->and($contact->first_name)->toBeNull()
        ->and(($this->in)(fn () => ContactIdentity::query()->where('type', 'anonymous_id')->where('value', 'aid-visita-0001')->value('contact_id')))->toBe($contact->id)
        ->and($message->channel)->toBe(Channel::Web)->and($message->direction)->toBe('in')
        // La URL sin consulta ni fragmento: pueden llevar datos personales.
        ->and($message->payload['page']['url'])->toBe('https://tienda.co/producto/x')
        ->and($message->payload['widget'])->toBe($this->widget)
        ->and(WebChatPresence::lastSeen($this->ws->id, $conversation->id)['page']['title'])->toBe('Producto X');

    // Con el token y solo con el navegador: la misma conversación.
    webChatSend($this, 'Es para Cali', ['chat_token' => $res->json('chat_token')])->assertCreated();
    webChatSend($this, 'Gracias')->assertCreated();
    expect(($this->in)(fn () => Conversation::query()->count()))->toBe(1)
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $conversation->id)->count()))->toBe(3)
        ->and(($this->in)(fn () => Contact::query()->count()))->toBe(1);

    // Sin widget del chat activo o con un texto vacío o muy largo, no entra.
    webChatSend($this, 'Hola', ['widget_id' => 'wg_01JD3QG7Y2V8K6N4M5P9R0S1T2'])->assertNotFound()->assertJsonPath('error', 'unknown_widget');
    webChatSend($this, '   ')->assertStatus(422)->assertJsonPath('error', 'invalid_request');
    webChatSend($this, str_repeat('a', 1001))->assertStatus(422);
    webChatSend($this, 'Hola', ['client_id' => 'x'])->assertStatus(422);
    $this->call('POST', '/p/pk_'.str_repeat('0', 32).'/chat/messages', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}')->assertNotFound()->assertJsonPath('error', 'unknown_site');
});

it('la sesión del sitio (user_token) y un navegador conocido usan el contacto que ya existe', function () {
    $ana = ($this->in)(function () {
        $ana = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'email' => 'ana@correo.co']);
        ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $ana->id, 'type' => 'customer_ref', 'value' => $this->site->id.':wc:77', 'site_id' => $this->site->id]);

        return $ana;
    });
    $luis = ($this->in)(function () {
        $luis = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luis']);
        ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $luis->id, 'type' => 'anonymous_id', 'value' => 'aid-luis-123456']);

        return $luis;
    });
    $userToken = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => time() + 3600]);

    $mine = webChatSend($this, '¿Ya salió mi pedido?', ['aid' => 'aid-nuevo-999999', 'user_token' => $userToken])->assertCreated();
    expect(webChatConversation($this, $mine->json('chat_token'))->contact_id)->toBe($ana->id);

    $known = webChatSend($this, 'Hola de nuevo', ['aid' => 'aid-luis-123456'])->assertCreated();
    expect(webChatConversation($this, $known->json('chat_token'))->contact_id)->toBe($luis->id);

    // Un user_token alterado no abre a nadie: entra como visitante nuevo.
    $bad = webChatSend($this, 'Hola', ['aid' => 'aid-otro-000001', 'user_token' => $userToken.'x'])->assertCreated();
    expect(webChatConversation($this, $bad->json('chat_token'))->contact_id)->not->toBeIn([$ana->id, $luis->id]);
});

it('el mismo client_id no duplica; otro visitante con ese client_id recibe 409', function () {
    $body = ['client_id' => 'cli-repetido-01', 'text' => 'Hola'];
    $first = webChatSend($this, 'Hola', $body)->assertCreated();
    $again = webChatSend($this, 'Hola', $body)->assertCreated();
    $withToken = webChatSend($this, 'Hola', $body + ['chat_token' => $first->json('chat_token')])->assertCreated();
    expect($again->json('message.id'))->toBe($first->json('message.id'))
        ->and($withToken->json('message.id'))->toBe($first->json('message.id'))
        ->and($again->json('message.client_id'))->toBe('cli-repetido-01')
        ->and(($this->in)(fn () => Message::query()->count()))->toBe(1);

    webChatSend($this, 'Hola', $body + ['aid' => 'aid-intruso-0001'])->assertStatus(409)->assertJsonPath('error', 'client_id_conflict');
});

it('el chat_token vencido, alterado, de otro sitio o de una conversación borrada da 401', function () {
    $token = webChatSend($this, 'Hola')->assertCreated()->json('chat_token');
    webChatPoll($this, $token)->assertOk();

    webChatPoll($this, null)->assertStatus(401)->assertJsonPath('error', 'chat_expired');
    webChatPoll($this, $token.'0')->assertStatus(401);
    webChatPoll($this, 'basura')->assertStatus(401);
    [$payload, $sig] = explode('.', $token);
    $forged = rtrim(strtr(base64_encode((string) json_encode(['cnv' => 'cnv_01JD3QG7Y2V8K6N4M5P9R0S1T2'] + json_decode(base64_decode(strtr($payload, '-_', '+/')), true))), '+/', '-_'), '=');
    webChatPoll($this, $forged.'.'.$sig)->assertStatus(401);
    webChatSend($this, 'Hola', ['chat_token' => $token.'0'])->assertStatus(401)->assertJsonPath('error', 'chat_expired');

    // Otro sitio del mismo negocio: su clave no acepta el token de este.
    [$other] = $this->connectedSite($this->ws, 'otra.co');
    webChatPoll($this, $token, [], '181.50.2.1', $other->public_key)->assertStatus(401);

    // Vencido a los 30 días.
    $this->travel(31)->days();
    webChatPoll($this, $token)->assertStatus(401);
    $this->travelBack();

    // Conversación borrada.
    ($this->in)(fn () => Conversation::query()->delete());
    webChatPoll($this, $token)->assertStatus(401);
});

it('la consulta trae solo lo del visitante y lo que se le envió: nunca notas, eventos ni fallidos', function () {
    $token = webChatSend($this, '¿Tienen la pintura azul?')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$conversation->publicId()}/notes", ['body' => 'Nota interna: cliente difícil'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$conversation->publicId()}/notes", ['body' => 'No ofrezcas descuentos', 'for_ai' => true])->assertCreated();
    webChatReply($this, $conversation->publicId(), 'Sí, la tenemos.');
    ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $conversation->contact_id, 'channel_account_id' => $conversation->channel_account_id, 'conversation_id' => $conversation->id,
        'channel' => 'web', 'provider' => 'web', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'failed', 'payload' => ['type' => 'text', 'text' => 'Borrador que falló'],
    ]));

    $res = webChatPoll($this, $token)->assertOk();
    $body = $res->getContent();
    expect(array_column($res->json('messages'), 'text'))->toBe(['¿Tienen la pintura azul?', 'Sí, la tenemos.'])
        ->and($res->json('messages.1.from'))->toBe('person')->and($res->json('messages.1.name'))->toBe('Laura')
        ->and($res->json('messages.0.name'))->toBeNull()
        ->and($body)->not->toContain('Nota interna')->not->toContain('descuentos')->not->toContain('Borrador')->not->toContain('opened')
        ->and($res->headers->get('Cache-Control'))->toContain('no-store');
});

it('consultar marca delivered y, con el chat a la vista, read; poll_ms según la espera; la bandeja ve al visitante', function () {
    $sent = webChatSend($this, 'Hola, ¿hacen envíos?', ['page' => ['url' => 'https://tienda.co/carrito', 'title' => 'Carrito']])->assertCreated();
    $token = $sent->json('chat_token');
    $conversation = webChatConversation($this, $token);

    $first = webChatPoll($this, $token)->assertOk();
    expect($first->json('poll_ms'))->toBe(2000)->and($first->json('typing'))->toBeFalse()->and($first->json('status'))->toBe('open')
        ->and($first->json('agent'))->toBe(['name' => 'Pinturas La 14', 'kind' => 'person'])
        ->and($first->json('cursor'))->toBe($sent->json('cursor'));

    webChatReply($this, $conversation->publicId(), 'Sí, a todo el país.');
    $reply = ($this->in)(fn () => Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')->sole());
    expect($reply->status)->toBe('sent')->and($reply->channel)->toBe(Channel::Web);

    $next = webChatPoll($this, $token, ['after' => $first->json('cursor')])->assertOk();
    expect(array_column($next->json('messages'), 'text'))->toBe(['Sí, a todo el país.'])
        ->and($next->json('cursor'))->toBe($reply->publicId())
        ->and($next->json('poll_ms'))->toBe(30000)
        ->and($reply->refresh()->status)->toBe('delivered')->and($reply->delivered_at)->not->toBeNull();

    $seen = webChatPoll($this, $token, ['after' => $next->json('cursor'), 'seen' => '1'])->assertOk();
    expect($seen->json('messages'))->toBe([])->and($seen->json('cursor'))->toBe($next->json('cursor'))->and($seen->json('poll_ms'))->toBe(8000)
        ->and($reply->refresh()->status)->toBe('read')->and($reply->read_at)->not->toBeNull();

    // La bandeja: canal «Web», el visitante en línea con su página y su nombre de visitante.
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?channel=web")->assertOk();
    $row = collect($list->json('data'))->firstWhere('id', $conversation->publicId());
    expect($row['channel'])->toBe('web')->and($row['no_window'])->toBeTrue()->and($row['window_open'])->toBeTrue()
        ->and($row['visitor']['online'])->toBeTrue()
        ->and($row['visitor']['page'])->toBe(['url' => 'https://tienda.co/carrito', 'title' => 'Carrito'])
        ->and($row['contact']['name'])->toStartWith('Visitante de la web');
    $this->travel(2)->minutes();
    $later = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?channel=web")->json('data'))->firstWhere('id', $conversation->publicId());
    expect($later['visitor']['online'])->toBeFalse()->and($later['visitor']['last_seen_at'])->not->toBeNull();
});

it('aislamiento: el token y la conversación de un espacio de trabajo no se ven desde otro', function () {
    $token = webChatSend($this, 'Hola desde la tienda uno')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);

    $otherOwner = $this->userWith2fa();
    $otherWs = $this->workspaceFor($otherOwner, 'Ferretería Dos');
    [$otherSite] = $this->connectedSite($otherWs, 'dos.co');
    webChatPoll($this, $token, [], '181.50.2.1', $otherSite->public_key)->assertStatus(401);
    $this->actingAs($otherOwner)->getJson("/api/w/{$otherWs->publicId()}/inbox/conversations/{$conversation->publicId()}")->assertNotFound();
    expect(collect($this->actingAs($otherOwner)->getJson("/api/w/{$otherWs->publicId()}/inbox/conversations")->json('data'))->pluck('id')->all())->not->toContain($conversation->publicId())
        ->and(app(CurrentWorkspace::class)->run($otherWs, fn () => ChannelAccount::query()->where('provider', 'web')->count()))->toBe(0)
        ->and(WebChatPresence::lastSeen($otherWs->id, $conversation->id))->toBeNull();
});

it('la bandeja da la conversación de WhatsApp del visitante («Seguir por WhatsApp») en una consulta y solo de su espacio de trabajo', function () {
    $ana = webChatConversation($this, webChatSend($this, 'Hola, soy Ana')->assertCreated()->json('chat_token'));
    $luis = webChatConversation($this, webChatSend($this, 'Hola, soy Luis', ['aid' => 'aid-visita-0002'])->assertCreated()->json('chat_token'));
    $pedro = webChatConversation($this, webChatSend($this, 'Hola, soy Pedro', ['aid' => 'aid-visita-0003'])->assertCreated()->json('chat_token'));
    $wa = fn (string $wsId, string $external) => ChannelAccount::query()->create(['workspace_id' => $wsId, 'channel' => 'whatsapp', 'provider' => 'imagina_whats',
        'display_name' => 'Ventas', 'status' => 'active', 'external_id' => $external, 'identity' => '+57310555000'.$external]);
    $chat = function (string $wsId, ChannelAccount $account, string $contactId, CarbonInterface $at): Conversation {
        $c = Conversation::query()->create(['workspace_id' => $wsId, 'channel_account_id' => $account->id, 'contact_id' => $contactId, 'status' => 'open']);
        $c->forceFill(['last_message_at' => $at])->save();

        return $c;
    };
    [$anaWa, $luisWa] = ($this->in)(function () use ($wa, $chat, $ana, $luis) {
        $ventas = $wa($this->ws->id, '7');
        // Ana escribió por dos números: gana la conversación más reciente.
        $chat($this->ws->id, $wa($this->ws->id, '8'), $ana->contact_id, now()->subDays(20));

        return [$chat($this->ws->id, $ventas, $ana->contact_id, now()->subDay()), $chat($this->ws->id, $ventas, $luis->contact_id, now()->subHours(2))];
    });
    // Otro espacio de trabajo con una conversación de WhatsApp que apunta (a la fuerza) al contacto de Pedro: no se ve.
    $otherWs = $this->workspaceFor($this->userWith2fa(), 'Ferretería Dos');
    app(CurrentWorkspace::class)->run($otherWs, fn () => $chat($otherWs->id, $wa($otherWs->id, '9'), $pedro->contact_id, now()));

    $lookups = 0;
    DB::listen(function ($q) use (&$lookups) {
        if (str_starts_with($q->sql, 'select `id`, `contact_id` from `conversations`') && in_array('whatsapp', $q->bindings, true)) {
            $lookups++;
        }
    });
    $rows = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?channel=web")->assertOk()->json('data'))->keyBy('id');
    expect($rows)->toHaveCount(3)
        ->and($rows[$ana->publicId()]['visitor']['whatsapp_conversation_id'])->toBe($anaWa->publicId())
        ->and($rows[$luis->publicId()]['visitor']['whatsapp_conversation_id'])->toBe($luisWa->publicId())
        ->and($rows[$pedro->publicId()]['visitor']['whatsapp_conversation_id'])->toBeNull()
        ->and($lookups)->toBe(1);

    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$ana->publicId()}")->assertOk()->assertJsonPath('visitor.whatsapp_conversation_id', $anaWa->publicId());
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$pedro->publicId()}")->assertOk()->assertJsonPath('visitor.whatsapp_conversation_id', null);
    // Una conversación de WhatsApp no trae `visitor`.
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$anaWa->publicId()}")->assertOk()->assertJsonPath('visitor', null);
});

it('límites: 8 mensajes por navegador al minuto, 40 consultas y 8 envíos de datos; 300 mensajes al día por chat', function () {
    $token = null;
    for ($i = 0; $i < 8; $i++) {
        $token = webChatSend($this, "Mensaje {$i}", [], '181.50.3.'.$i)->assertCreated()->json('chat_token');
    }
    webChatSend($this, 'Uno más', [], '181.50.3.99')->assertStatus(429)->assertJsonPath('error', 'rate_limited');

    for ($i = 0; $i < 40; $i++) {
        webChatPoll($this, $token, [], '181.50.4.'.$i)->assertOk();
    }
    webChatPoll($this, $token, [], '181.50.4.99')->assertStatus(429);

    for ($i = 0; $i < 8; $i++) {
        webChatPost($this, 'chat/contact', ['chat_token' => $token, 'aid' => 'aid-visita-0001', 'name' => 'Ana'], '181.50.5.'.$i)->assertOk();
    }
    webChatPost($this, 'chat/contact', ['chat_token' => $token, 'aid' => 'aid-visita-0001', 'name' => 'Ana'], '181.50.5.99')->assertStatus(429)->assertJsonPath('ok', false);

    // El tope diario por conversación.
    $conversation = webChatConversation($this, $token);
    $rows = [];
    for ($i = 0; $i < 300; $i++) {
        $rows[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $conversation->contact_id, 'channel_account_id' => $conversation->channel_account_id,
            'conversation_id' => $conversation->id, 'channel' => 'web', 'provider' => 'web', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'created_at' => now(), 'updated_at' => now()];
    }
    DB::table('messages')->insert($rows);
    webChatSend($this, 'Otro', ['aid' => 'aid-visita-0001', 'chat_token' => $token], '181.50.6.1')->assertStatus(429);
});

it('SendPolicy: por el chat de la web solo salen respuestas de servicio desde la bandeja o el agente', function () {
    $token = webChatSend($this, 'Hola')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);
    $send = fn (MessageKind $kind, string $source, ?string $contactId = null) => ($this->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $contactId ?? $conversation->contact_id, Channel::Web, $kind, $source, context: ['text' => 'Hola'],
        idempotencyKey: 'prueba:'.Str::ulid(), channelAccountId: $conversation->channel_account_id,
    )));

    expect($send(MessageKind::Marketing, 'campaign')->reason)->toBe('web_chat_service_only')
        ->and($send(MessageKind::Marketing, 'inbox')->reason)->toBe('web_chat_service_only')
        ->and($send(MessageKind::Service, 'flow')->reason)->toBe('web_chat_service_only');
    $stranger = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Nadie']));
    expect($send(MessageKind::Service, 'inbox', $stranger->id)->reason)->toBe('no_address');
    $ok = $send(MessageKind::Service, 'inbox');
    expect($ok->status)->toBe('queued')
        ->and(($this->in)(fn () => Message::query()->find($ok->messageId))->status)->toBe('sent');
});

it('el agente responde por la web con el contexto de la página y el visitante lo ve con su nombre', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'persona_name' => 'Sofía', 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $ai = FakeAiGateway::install()->reply('¡Hola! Sí, enviamos a Cali. ¿Qué color te gusta?');

    $sent = webChatSend($this, '¿Hacen envíos a Cali?', ['page' => ['url' => 'https://tienda.co/p/88', 'title' => 'Pintura Azul Galón', 'type' => 'product', 'product_id' => '88']])
        ->assertCreated();
    $conversation = webChatConversation($this, $sent->json('chat_token'));

    $turn = ($this->in)(fn () => AgentTurn::query()->where('conversation_id', $conversation->id)->sole());
    $request = collect($ai->requests)->first(fn ($r) => $r['request']->feature === 'sales_agent')['request'];
    expect($turn->status)->toBe('replied')
        ->and($request->system)->toContain('chat de la web')
        ->and(json_encode($request->messages, JSON_UNESCAPED_UNICODE))->toContain('Pintura Azul Galón')->toContain('Canal: el chat de la web');

    $poll = webChatPoll($this, $sent->json('chat_token'), ['seen' => '1'])->assertOk();
    expect($poll->json('messages.1'))->toMatchArray(['from' => 'agent', 'name' => 'Sofía', 'text' => '¡Hola! Sí, enviamos a Cali. ¿Qué color te gusta?'])
        ->and($poll->json('agent'))->toBe(['name' => 'Sofía', 'kind' => 'ai'])
        ->and($poll->json('poll_ms'))->toBe(8000);

    // Con una persona que tomó el chat, el widget muestra su nombre de pila.
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$conversation->publicId()}/take")->assertOk();
    expect(webChatPoll($this, $sent->json('chat_token'))->json('agent'))->toBe(['name' => 'Laura', 'kind' => 'person']);
});

it('chat/contact une el correo y el WhatsApp al contacto del chat con su consentimiento, sin fusionar con otro', function () {
    $token = webChatSend($this, 'Quiero que me escriban')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);

    webChatPost($this, 'chat/contact', ['chat_token' => $token, 'aid' => 'aid-visita-0001', 'name' => 'Marta Gómez', 'email' => 'marta@correo.co', 'phone' => '300 765 4321',
        'consents' => ['email' => true, 'whatsapp' => true]])->assertOk()->assertExactJson(['ok' => true]);
    $contact = ($this->in)(fn () => Contact::query()->findOrFail($conversation->contact_id));
    $consents = ($this->in)(fn () => ContactConsent::query()->where('contact_id', $contact->id)->where('status', 'granted')->pluck('channel')->sort()->values()->all());
    expect($contact->first_name)->toBe('Marta')->and($contact->last_name)->toBe('Gómez')
        ->and($contact->email_bidx)->toBe(BlindIndex::email($this->ws->id, 'marta@correo.co'))
        ->and($contact->phone_bidx)->toBe(BlindIndex::phone($this->ws->id, '+573007654321'))
        ->and($consents)->toBe(['email', 'whatsapp'])
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'contact_details')->exists()))->toBeTrue();

    // Otro visitante escribe el correo de Marta: el dato queda en Marta y su chat no se fusiona con ella.
    $otherToken = webChatSend($this, 'Hola', ['aid' => 'aid-otra-persona1'], '181.50.7.1')->assertCreated()->json('chat_token');
    $other = webChatConversation($this, $otherToken);
    webChatPost($this, 'chat/contact', ['chat_token' => $otherToken, 'aid' => 'aid-otra-persona1', 'email' => 'marta@correo.co', 'consents' => ['email' => true]], '181.50.7.2')->assertOk();
    expect($other->refresh()->contact_id)->not->toBe($contact->id)
        ->and(($this->in)(fn () => Contact::query()->findOrFail($other->contact_id))->email_bidx)->toBeNull()
        ->and(($this->in)(fn () => Contact::query()->whereKey($contact->id)->value('merged_into_id')))->toBeNull()
        ->and(($this->in)(fn () => ContactIdentity::query()->where('type', 'anonymous_id')->where('value', 'aid-otra-persona1')->value('contact_id')))->toBe($other->contact_id);

    webChatPost($this, 'chat/contact', ['chat_token' => $token, 'aid' => 'aid-visita-0001'], '181.50.7.3')->assertStatus(422)->assertJsonPath('ok', false);
    webChatPost($this, 'chat/contact', ['chat_token' => $token, 'email' => 'no-es-correo'], '181.50.7.4')->assertStatus(422)->assertJsonPath('error', 'invalid_request');
    webChatPost($this, 'chat/contact', ['chat_token' => $token, 'phone' => '12'], '181.50.7.5')->assertStatus(422);
    webChatPost($this, 'chat/contact', ['chat_token' => 'basura', 'email' => 'x@correo.co'], '181.50.7.6')->assertStatus(401)->assertJsonPath('error', 'chat_expired');
});

it('widgets.json: sin el chat con el plugin 0.1.5; con la 0.1.6 el chat y una sola burbuja con WhatsApp', function () {
    DB::table('channel_accounts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'identity' => '+57 300 123 4567', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);
    webChatWidgetWa($this);

    $kinds = fn () => collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->assertOk()->json('widgets'))->pluck('kind')->sort()->values()->all();
    $this->site->forceFill(['plugin_version' => '0.1.5'])->save();
    expect($kinds())->toBe(['wa_widget']);

    $this->site->forceFill(['plugin_version' => '0.1.6'])->save();
    expect($kinds())->toBe(['web_chat']);
    $chat = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home")->json('widgets'))->firstWhere('kind', 'web_chat');
    expect($chat['chat']['whatsapp_number'])->toBe('573001234567')->and($chat['chat']['agent_name'])->toBe('Pinturas La 14')
        ->and($chat['targeting']['trigger']['type'])->toBe('immediate')
        ->and($chat['slot'])->toBeNull()
        ->and($chat['content'])->toHaveKeys(['title', 'subtitle', 'greeting', 'placeholder', 'whatsapp', 'proactive']);

    // Sin WhatsApp dentro del chat, el botón de WhatsApp sale aparte.
    $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$this->widget}", ['variants' => [['content' => ['title' => 'Chatea con nosotros', 'greeting' => '¡Hola!', 'placeholder' => 'Escribe…', 'whatsapp' => false]]]])->assertOk();
    expect($kinds())->toBe(['wa_widget', 'web_chat']);
});

/** El botón de WhatsApp prendido junto al chat. */
function webChatWidgetWa($test): void
{
    $id = $test->actingAs($test->owner)->postJson("{$test->api}/onsite/widgets", ['name' => 'WA', 'kind' => 'wa_widget'])->assertCreated()->json('id');
    $test->actingAs($test->owner)->patchJson("{$test->api}/onsite/widgets/{$id}", ['variants' => [['content' => ['title' => 'Escríbenos', 'cta' => 'Abrir', 'wa' => ['number' => '+57 300 123 4567', 'text' => 'Hola']]]]])->assertOk();
    $test->actingAs($test->owner)->postJson("{$test->api}/onsite/widgets/{$id}/activate")->assertOk();
}

it('onsite/options avisa los sitios con un plugin anterior a la 0.1.6 y activar el chat crea la cuenta del canal', function () {
    $this->site->forceFill(['plugin_version' => '0.1.5'])->save();
    $options = $this->actingAs($this->owner)->getJson("{$this->api}/onsite/options")->assertOk()->json('web_chat');
    expect($options['min_plugin'])->toBe('0.1.6')
        ->and($options['outdated_sites'])->toBe([['id' => $this->site->publicId(), 'name' => 'tienda.co', 'plugin_version' => '0.1.5']]);

    // La cuenta del canal nace al activar el widget (beforeEach) y la bandeja la lista; Ajustes → Canales no.
    $account = ($this->in)(fn () => ChannelAccount::query()->where('provider', 'web')->sole());
    expect($account->status)->toBe('active')->and($account->is_default)->toBeFalse()
        ->and(collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->json('data'))->pluck('channel')->all())->not->toContain('web');
});

it('el sitio desconectado no atiende el chat', function () {
    Site::query()->whereKey($this->site->id)->update(['status' => Site::STATUS_DISCONNECTED]);
    webChatSend($this, 'Hola')->assertNotFound();
});
