<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Support\CaseInput;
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
use App\Domain\Messaging\WebChat\WebChat;
use App\Domain\Messaging\WebChat\WebChatAccounts;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSettings;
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

    // Con el token: la misma conversación. Solo con el navegador, sin el token, no se retoma (0.67.0, B1: cualquiera puede
    // mandar el `aid` de otro): empieza otra conversación, con otro visitante, que no ve los mensajes de la primera.
    webChatSend($this, 'Es para Cali', ['chat_token' => $res->json('chat_token')])->assertCreated();
    $other = webChatSend($this, 'Gracias')->assertCreated();
    expect(($this->in)(fn () => Conversation::query()->count()))->toBe(2)
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $conversation->id)->count()))->toBe(2)
        ->and(($this->in)(fn () => Contact::query()->count()))->toBe(2)
        ->and(webChatConversation($this, $other->json('chat_token'))->id)->not->toBe($conversation->id)
        ->and(collect(webChatPoll($this, $other->json('chat_token'))->assertOk()->json('messages'))->pluck('text')->all())->toBe(['Gracias']);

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
        ->and($options['outdated_sites'])->toBe([['id' => $this->site->publicId(), 'name' => 'tienda.co', 'plugin_version' => '0.1.5']])
        // 0.26.0: el nombre con el que responde (la vista previa) y si hay un WhatsApp para «Seguir por WhatsApp».
        ->and($options['agent_name'])->toBe(($this->in)(fn () => WebChat::agentName($this->ws)))
        ->and($options['has_whatsapp'])->toBeBool()
        ->and($options['redesign_plugin'])->toBe('0.1.8')->and($options['old_chat_sites'])->toBe([]);

    // Con el plugin 0.1.6 o 0.1.7 el sitio muestra el chat de antes; con el 0.1.8, el nuevo.
    $this->site->forceFill(['plugin_version' => '0.1.7'])->save();
    $options = $this->actingAs($this->owner)->getJson("{$this->api}/onsite/options")->assertOk()->json('web_chat');
    expect($options['outdated_sites'])->toBe([])
        ->and($options['old_chat_sites'])->toBe([['id' => $this->site->publicId(), 'name' => 'tienda.co', 'plugin_version' => '0.1.7']]);
    $this->site->forceFill(['plugin_version' => '0.1.8'])->save();
    $all = $this->actingAs($this->owner)->getJson("{$this->api}/onsite/options")->assertOk();
    expect($all->json('web_chat.old_chat_sites'))->toBe([])
        // 0.26.1: los widgets de la tienda nuevos (clic en un elemento, barra, colores de la marca) llegan con el 0.1.9.
        ->and($all->json('store_widgets'))->toBe(['plugin' => '0.1.9', 'old_sites' => [['id' => $this->site->publicId(), 'name' => 'tienda.co', 'plugin_version' => '0.1.8']]]);
    $this->site->forceFill(['plugin_version' => '0.1.9'])->save();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/onsite/options")->assertOk()->json('store_widgets.old_sites'))->toBe([]);

    // La cuenta del canal nace al activar el widget (beforeEach) y la bandeja la lista; Ajustes → Canales no.
    $account = ($this->in)(fn () => ChannelAccount::query()->where('provider', 'web')->sole());
    expect($account->status)->toBe('active')->and($account->is_default)->toBeFalse()
        ->and(collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->json('data'))->pluck('channel')->all())->not->toContain('web');
});

it('el sitio desconectado no atiende el chat', function () {
    Site::query()->whereKey($this->site->id)->update(['status' => Site::STATUS_DISCONNECTED]);
    webChatSend($this, 'Hola')->assertNotFound();
});

/*
 * 0.26.0 (docs/diseno/chat-web.md §7): el chat rediseñado. Opciones para tocar y tarjetas de producto o carrito en lo que
 * consulta el navegador, la calificación al cerrar, «ya dejó sus datos», las opciones nuevas del widget y sus resultados.
 */

it('las opciones van aparte del texto y los enlaces a productos del catálogo salen como tarjeta con el enlace rastreado', function () {
    $token = webChatSend($this, '¿Tienen la camisa de lino?')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);
    ($this->in)(function () {
        foreach ([['p-1', 'Camisa de lino', 'https://tienda.co/producto/camisa-lino/', 'https://tienda.co/img/camisa.jpg', '89000', '120000', '89000', 'instock'],
            ['p-2', 'Gorra', 'https://tienda.co/producto/gorra/', 'http://tienda.co/img/gorra.jpg', '30000', '30000', null, 'outofstock']] as [$ext, $name, $url, $img, $price, $regular, $sale, $stock]) {
            DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => $ext,
                'type' => 'simple', 'name' => $name, 'permalink' => $url, 'image_url' => $img, 'price' => $price, 'regular_price' => $regular, 'sale_price' => $sale,
                'currency' => 'COP', 'stock_status' => $stock, 'status' => 'publish', 'content_hash' => md5($name), 'created_at' => now(), 'updated_at' => now()]);
        }
    });
    webChatReply($this, $conversation->publicId(), 'Sí, mírala: https://tienda.co/producto/camisa-lino?utm_source=x y la gorra http://tienda.co/producto/gorra');
    $reply = ($this->in)(fn () => Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')->latest('id')->firstOrFail());
    ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $conversation->contact_id, 'channel_account_id' => $conversation->channel_account_id, 'conversation_id' => $conversation->id,
        'channel' => 'web', 'provider' => 'web', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'sent_at' => now(),
        'payload' => ['type' => 'text', 'text' => "¿Qué talla prefieres?\n\n1. S\n2. M\n\nResponde con el número de tu opción (1 a 2).",
            'options' => [['n' => 1, 'id' => 'size:s', 'title' => 'S'], ['n' => 2, 'id' => 'size:m', 'title' => 'M']]],
    ]));

    // El chat de antes (plugins 0.1.6 y 0.1.7) no pide `v=2`: recibe el texto completo, con la lista, y nada aparte.
    $legacy = webChatPoll($this, $token)->assertOk()->json('messages');
    expect(end($legacy)['text'])->toContain("1. S\n2. M")->and(end($legacy))->not->toHaveKey('options')
        ->and(collect($legacy)->firstWhere('id', $reply->publicId()))->not->toHaveKey('cards');

    $messages = webChatPoll($this, $token, ['v' => 2])->assertOk()->json('messages');
    $withCards = collect($messages)->firstWhere('id', $reply->publicId());
    $cards = $withCards['cards'];
    expect($cards)->toHaveCount(2)
        ->and($cards[0])->toMatchArray(['kind' => 'product', 'title' => 'Camisa de lino', 'image' => 'https://tienda.co/img/camisa.jpg', 'price' => '89000.00',
            'regular_price' => '120000.00', 'currency' => 'COP'])
        ->and($cards[0]['url'])->toContain('/c/')->and($withCards['text'])->toContain($cards[0]['url'])
        ->and($cards[1])->toMatchArray(['kind' => 'product', 'title' => 'Gorra', 'out_of_stock' => true])
        ->and($cards[1])->not->toHaveKey('image')->and($cards[1])->not->toHaveKey('regular_price')
        ->and($messages[0])->not->toHaveKey('cards')->not->toHaveKey('options');
    $asked = end($messages);
    expect($asked['text'])->toBe('¿Qué talla prefieres?')->and($asked['options'])->toBe([['n' => 1, 'title' => 'S'], ['n' => 2, 'title' => 'M']]);

    // Tocar una opción manda su título: el hub la reconoce como la respuesta del número.
    $tap = webChatSend($this, 'M', ['chat_token' => $token])->assertCreated();
    $chosen = ($this->in)(fn () => Message::query()->whereKey(substr($tap->json('message.id'), 4))->firstOrFail());
    expect(($chosen->payload ?? [])['button_payload'] ?? null)->toBe('size:m');
});

it('el enlace para comprar o pagar sale como tarjeta de carrito', function () {
    $token = webChatSend($this, 'Quiero comprar')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);
    ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $conversation->contact_id, 'channel_account_id' => $conversation->channel_account_id, 'conversation_id' => $conversation->id,
        'channel' => 'web', 'provider' => 'web', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'sent_at' => now(),
        'payload' => ['type' => 'text', 'text' => 'Tu carrito: https://tienda.co/?igr_cart=abc123', 'sell' => ['kind' => 'cart', 'cart_id' => 'x']],
    ]));
    $last = collect(webChatPoll($this, $token, ['v' => 2])->assertOk()->json('messages'))->last();
    expect($last['cards'])->toBe([['kind' => 'cart', 'url' => 'https://tienda.co/?igr_cart=abc123']]);
});

it('calificar: solo con el chat cerrado, de 1 a 5, una por cierre; queda en la bandeja y en los resultados', function () {
    $token = webChatSend($this, 'Gracias por todo')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);
    webChatPost($this, 'chat/rating', ['chat_token' => $token, 'score' => 5])->assertStatus(409)->assertJsonPath('error', 'not_closed');

    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$conversation->publicId()}", ['status' => 'closed'])->assertOk();
    expect(webChatPoll($this, $token)->json('rated'))->toBeFalse();
    foreach ([0, 6, '5', null, 4.5] as $bad) {
        webChatPost($this, 'chat/rating', ['chat_token' => $token, 'score' => $bad])->assertStatus(422)->assertJsonPath('message', 'Elige una calificación de 1 a 5.');
    }
    webChatPost($this, 'chat/rating', ['chat_token' => $token, 'score' => 2])->assertOk()->assertExactJson(['ok' => true]);
    webChatPost($this, 'chat/rating', ['chat_token' => $token, 'score' => 4])->assertOk();
    $events = fn () => ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'visitor_rating')->get());
    expect($events())->toHaveCount(1)->and($events()->first()->data)->toBe(['score' => 4, 'ai' => false, 'via' => 'web'])->and($events()->first()->actor)->toBe('contact')
        ->and(webChatPoll($this, $token)->json('rated'))->toBeTrue()
        ->and($conversation->refresh()->status)->toBe('closed');

    // Vuelve a escribir: la conversación se reabre y el próximo cierre se puede calificar otra vez.
    webChatSend($this, 'Una pregunta más', ['chat_token' => $token])->assertCreated();
    $this->travel(1)->minutes();
    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$conversation->publicId()}", ['status' => 'closed'])->assertOk();
    expect(webChatPoll($this, $token)->json('rated'))->toBeFalse();
    webChatPost($this, 'chat/rating', ['chat_token' => $token, 'score' => 5])->assertOk();
    expect($events())->toHaveCount(2);

    $history = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$conversation->publicId()}")->assertOk()->getContent();
    expect($history)->toContain('visitor_rating');
});

it('cerrar varios chats a la vez tampoco le pregunta a quien vuelve al chat de la web; cerrar uno, sí', function () {
    $token = webChatSend($this, 'Hola')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/bulk", ['action' => 'close', 'conversations' => [$conversation->publicId()]])->assertOk()->assertJsonPath('done', 1);
    expect(webChatPoll($this, $token)->assertJsonPath('status', 'closed')->json('rated'))->toBeTrue();

    // Vuelve a escribir y ese chat se cierra solo: como siempre.
    webChatSend($this, 'Una pregunta más', ['chat_token' => $token])->assertCreated();
    $this->travel(1)->minutes();
    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$conversation->publicId()}", ['status' => 'closed'])->assertOk();
    expect(webChatPoll($this, $token)->assertJsonPath('status', 'closed')->json('rated'))->toBeFalse();
});

it('known: ya dejó cómo seguir la conversación (el contacto tiene correo o WhatsApp, o lo escribió en este chat)', function () {
    $token = webChatSend($this, 'Hola')->assertCreated()->json('chat_token');
    expect(webChatPoll($this, $token)->json('known'))->toBeFalse();
    webChatPost($this, 'chat/contact', ['chat_token' => $token, 'aid' => 'aid-visita-0001', 'phone' => '300 111 2233', 'consents' => ['whatsapp' => false]])->assertOk();
    expect(webChatPoll($this, $token)->json('known'))->toBeTrue();

    // Un cliente con sesión en el sitio ya es conocido desde el primer mensaje.
    ($this->in)(function () {
        $ana = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'email' => 'ana@correo.co', 'email_bidx' => BlindIndex::email($this->ws->id, 'ana@correo.co')]);
        ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $ana->id, 'type' => 'customer_ref', 'value' => $this->site->id.':wc:88', 'site_id' => $this->site->id]);
    });
    $userToken = SiteToken::sign($this->secret, ['ref' => 'wc:88', 'site' => $this->site->publicId(), 'exp' => time() + 3600]);
    $other = webChatSend($this, 'Hola, soy Ana', ['aid' => 'aid-ana-00000001', 'user_token' => $userToken], '181.50.9.1')->assertCreated()->json('chat_token');
    expect(webChatPoll($this, $other, [], '181.50.9.1')->json('known'))->toBeTrue();
});

it('las opciones nuevas del widget se validan y un chat de antes recibe las de fábrica', function () {
    $design = ['color' => '#0F766E', 'position' => 'left', 'mode' => 'dark', 'launcher' => 'label', 'avatar_url' => 'https://tienda.co/ana.jpg', 'offset_bottom' => 90, 'offset_side' => 12];
    $content = ['title' => 'Hablemos', 'subtitle' => 'Respondemos al instante', 'greeting' => '¡Hola!', 'placeholder' => 'Escribe…', 'whatsapp' => false,
        'launcher_text' => '¿Dudas?', 'suggestions' => ['¿Hacen envíos?', '  ', '¿HACEN ENVÍOS?', '¿Tienen garantía?'], 'contact' => 'early', 'rating' => false, 'sound' => false,
        'proactive' => ['enabled' => false, 'delay' => 20, 'page_types' => ['product'], 'text' => '¿Te ayudo?']];
    $patch = fn (array $d, array $c) => $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$this->widget}", ['variants' => [['design' => $d, 'content' => $c]]]);
    $ok = $patch($design, $content)->assertOk();
    expect($ok->json('variants.0.design.mode'))->toBe('dark')->and($ok->json('variants.0.content.suggestions'))->toBe(['¿Hacen envíos?', '¿Tienen garantía?'])
        ->and($ok->json('variants.0.content.contact'))->toBe('early')->and($ok->json('variants.0.content.rating'))->toBeFalse();
    $entry = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->json('widgets'))->firstWhere('kind', 'web_chat');
    expect($entry['design'])->toMatchArray(['mode' => 'dark', 'launcher' => 'label', 'avatar' => 'https://tienda.co/ana.jpg', 'offset_bottom' => 90, 'offset_side' => 12])
        ->and($entry['content'])->toMatchArray(['launcher_text' => '¿Dudas?', 'contact' => 'early', 'sound' => false]);

    // La foto sin https es un error claro; lo demás se recorta o vuelve a lo de fábrica, como en los otros widgets.
    $patch(['avatar_url' => 'http://tienda.co/a.jpg'] + $design, $content)->assertStatus(422)->assertJsonValidationErrors(['design.avatar_url']);
    $fixed = $patch(['mode' => 'neon', 'launcher' => 'grande', 'offset_bottom' => 400, 'offset_side' => -3] + $design,
        ['contact' => 'siempre', 'suggestions' => ['1', '2', '3', '4', '5', str_repeat('a', 70)]] + $content)->assertOk();
    expect($fixed->json('variants.0.design'))->toMatchArray(['mode' => 'light', 'launcher' => 'icon', 'offset_bottom' => 160, 'offset_side' => 8])
        ->and($fixed->json('variants.0.content.contact'))->toBe('handoff')
        ->and($fixed->json('variants.0.content.suggestions'))->toBe(['1', '2', '3', '4']);
    expect($patch($design, ['suggestions' => [str_repeat('a', 70)]] + $content)->assertOk()->json('variants.0.content.suggestions.0'))->toHaveLength(60);

    // Un widget guardado antes de la 0.26.0 (sin las llaves nuevas) sale con lo de fábrica.
    ($this->in)(function () {
        $widget = OnsiteWidget::query()->whereKey(substr($this->widget, 3))->firstOrFail();
        $old = fn (array $content) => array_diff_key($content, array_flip(['suggestions', 'contact', 'rating', 'sound', 'launcher_text']));
        $design = array_intersect_key((array) $widget->design, array_flip(['color', 'position']));
        $variants = array_map(fn (array $v) => ['design' => $design, 'content' => $old((array) $v['content'])] + $v, (array) $widget->variants);
        $widget->forceFill(['content' => $old((array) $widget->content), 'design' => $design, 'variants' => $variants])->save();
    });
    WidgetsCache::bump($this->ws->id);
    $old = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->json('widgets'))->firstWhere('kind', 'web_chat');
    expect($old['design'])->toMatchArray(['mode' => 'light', 'launcher' => 'icon', 'avatar' => null, 'offset_bottom' => 20, 'offset_side' => 20])
        ->and($old['content'])->toMatchArray(['contact' => 'handoff', 'rating' => true, 'sound' => true])
        ->and($old['content']['suggestions'])->toHaveCount(3);
});

it('resultados del chat: chats, solo la IA, con el equipo, traspasos, datos, calificaciones y ventas, sin mezclar espacios de trabajo', function () {
    // Tres chats: uno lo atiende el equipo y deja sus datos; otro se pasa a una persona; otro solo la IA y califica.
    $team = webChatSend($this, 'Hola, ¿hacen envíos?', [], '181.50.3.1')->assertCreated()->json('chat_token');
    $teamConv = webChatConversation($this, $team);
    webChatReply($this, $teamConv->publicId(), 'Sí, a todo el país.');
    webChatPost($this, 'chat/contact', ['chat_token' => $team, 'aid' => 'aid-visita-0001', 'email' => 'luis@correo.co', 'consents' => ['email' => true]], '181.50.3.2')->assertOk();

    $handed = webChatSend($this, 'Quiero hablar con alguien', ['aid' => 'aid-visita-0002'], '181.50.3.3')->assertCreated()->json('chat_token');
    $handedConv = webChatConversation($this, $handed);
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $handedConv->id, 'handoff', 'ai', ['reason' => 'asked_human']));

    $ai = webChatSend($this, '¿Tienen garantía?', ['aid' => 'aid-visita-0003'], '181.50.3.4')->assertCreated()->json('chat_token');
    $aiConv = webChatConversation($this, $ai);
    $aiReply = ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $aiConv->contact_id, 'channel_account_id' => $aiConv->channel_account_id, 'conversation_id' => $aiConv->id,
        'channel' => 'web', 'provider' => 'web', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'sent_at' => now(),
        'payload' => ['type' => 'text', 'text' => 'Sí, de un año.'],
    ]));
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $aiConv->id, 'message', 'ai', ['message' => $aiReply->publicId(), 'type' => 'text']));
    // La respuesta automática y una automatización también escriben ahí, y no son el equipo (0.93.0).
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $aiConv->id, 'message', 'auto', ['type' => 'text']));
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $aiConv->id, 'message', 'flow', ['type' => 'text']));
    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$aiConv->publicId()}", ['status' => 'closed'])->assertOk();
    webChatPost($this, 'chat/rating', ['chat_token' => $ai, 'score' => 5], '181.50.3.5')->assertOk();
    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$teamConv->publicId()}", ['status' => 'closed'])->assertOk();
    webChatPost($this, 'chat/rating', ['chat_token' => $team, 'score' => 3], '181.50.3.6')->assertOk();

    // Un pedido pagado por el mensaje de la IA y otro que no viene del chat.
    foreach ([[$aiReply->id, '150000'], [null, '99000']] as [$message, $total]) {
        DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => (string) Str::uuid(),
            'contact_id' => $aiConv->contact_id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'total' => $total, 'total_ws' => $total,
            'attributed_message_id' => $message, 'created_at' => now(), 'updated_at' => now()]);
    }

    // Otro espacio de trabajo con su propio chat no se cuenta.
    $otherOwner = $this->userWith2fa();
    $otherWs = $this->workspaceFor($otherOwner, 'Ferretería Dos');
    [$otherSite] = $this->connectedSite($otherWs, 'dos.co');
    app(CurrentWorkspace::class)->run($otherWs, function () use ($otherWs, $otherSite) {
        $account = WebChatAccounts::forSite($otherSite);
        $someone = Contact::query()->create(['workspace_id' => $otherWs->id, 'first_name' => 'Otra']);
        $conv = Conversation::query()->create(['workspace_id' => $otherWs->id, 'contact_id' => $someone->id, 'channel_account_id' => $account->id, 'status' => 'open']);
        Message::query()->create(['workspace_id' => $otherWs->id, 'contact_id' => $someone->id, 'channel_account_id' => $account->id, 'conversation_id' => $conv->id, 'channel' => 'web', 'provider' => 'web',
            'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbound', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Hola']]);
    });

    $stats = $this->actingAs($this->owner)->getJson("{$this->api}/onsite/widgets/{$this->widget}/stats?days=7")->assertOk();
    expect($stats->json('chat.totals'))->toMatchArray([
        'chats' => 3, 'ai_only' => 1, 'with_team' => 1, 'handoffs' => 1, 'contacts' => 1,
        'ratings' => 2, 'rating_avg' => 4, 'rating_happy' => 0.5, 'orders' => 1, 'revenue' => '150000.00',
    ])->and($stats->json('chat.daily'))->toHaveCount(7)->and(array_sum(array_column($stats->json('chat.daily'), 'chats')))->toBe(3)
        ->and($stats->json('currency'))->toBe('COP')->and($stats->json())->not->toHaveKey('totals');

    // El que terminó en un caso no lo resolvió la IA, aunque nadie del equipo haya escrito ahí (0.94.0).
    ($this->in)(fn () => app(CaseDesk::class)->open(new CaseInput('claim', 'Llegó roto', Contact::query()->findOrFail($aiConv->contact_id), chat: $aiConv, tell: false), 'agent'));
    expect($this->actingAs($this->owner)->getJson("{$this->api}/onsite/widgets/{$this->widget}/stats?days=7")->assertOk()->json('chat.totals'))->toMatchArray(['chats' => 3, 'ai_only' => 0, 'ai_rate' => 0]);

    // Un popup sigue con sus resultados de siempre.
    $popup = $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets", ['name' => 'Popup', 'kind' => 'popup'])->assertCreated()->json('id');
    expect($this->actingAs($this->owner)->getJson("{$this->api}/onsite/widgets/{$popup}/stats")->assertOk()->json())->toHaveKey('totals')->not->toHaveKey('chat');
});

it('quien quiere comprar por el chat de la web entra al embudo con su propio origen, una sola vez, y su venta es de los chats (0.76.0)', function () {
    $token = webChatSend($this, 'Hola, quiero comprar 3 galones de pintura')->assertCreated()->json('chat_token');
    $conversation = webChatConversation($this, $token);
    $leads = fn () => ($this->in)(fn () => Lead::query()->where('contact_id', $conversation->contact_id)->get());

    $lead = $leads()->sole();
    expect($lead->origin)->toBe('web_chat')->and($lead->origin_ref)->toBe($conversation->id)->and($lead->source)->toBe(['channel' => 'web_chat'])
        ->and(collect($lead->score_reasons)->pluck('signal')->all())->toContain('whatsapp_click');
    // El contrato (v18) conoce el origen: el evento llega a la analítica.
    $events = $this->chRows($this->ws, "SELECT JSONExtractString(toJSONString(properties), 'origin') AS origin FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'lead.created'");
    expect(array_column($events, 'origin'))->toBe(['web_chat']);

    // Otro mensaje y «Agregar al embudo» usan el mismo lead.
    webChatSend($this, 'Quiero comprar también rodillos', ['chat_token' => $token])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$conversation->publicId()}/lead")->assertOk()->assertJsonPath('lead.id', $lead->publicId());
    expect($leads())->toHaveCount(1);

    // Se filtra por su origen y, al ganarlo, la venta sale de los chats.
    $this->actingAs($this->owner)->getJson("{$this->api}/leads?origin=web_chat")->assertOk()->assertJsonPath('data.0.id', $lead->publicId());
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$lead->publicId()}/stage", ['stage' => 'won', 'value' => 90000])->assertOk();
    $money = app(MoneyGenerated::class)->fromConversations($this->ws, now()->subDay()->toImmutable(), now()->addDay()->toImmutable());
    expect($money['leads'])->toBe(['revenue' => '90000.00', 'orders' => 1]);
});

it('con «Preguntarme antes» el chat de la web queda por confirmar y dice de dónde viene (0.76.0)', function () {
    ($this->in)(fn () => LeadSettings::for($this->ws->id)->forceFill(['workspace_id' => $this->ws->id, 'chat_leads' => 'suggest'])->save());
    $conversation = webChatConversation($this, webChatSend($this, 'Hola, quiero comprar 3 galones de pintura')->assertCreated()->json('chat_token'));
    expect(($this->in)(fn () => Lead::query()->count()))->toBe(0);

    $this->actingAs($this->owner)->getJson("{$this->api}/leads/review")->assertOk()->assertJsonPath('suggested.0.channel', 'web_chat');
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/review/confirm", ['conversation_id' => $conversation->publicId()])->assertCreated();
    expect(($this->in)(fn () => Lead::query()->sole())->origin)->toBe('web_chat');
});

it('los leads que se habían agregado desde el chat de la web pasan a su origen, y se puede deshacer (0.76.0)', function () {
    $make = fn (array $source) => ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'stage' => 'new', 'origin' => 'manual', 'source' => $source,
        'contact_id' => Contact::query()->create(['workspace_id' => $this->ws->id])->id, 'score' => 0, 'temperature' => 'cold', 'score_reasons' => []]));
    $web = $make(['channel' => 'web_chat', 'via' => 'team']);
    $byHand = $make(['channel' => 'manual']);
    $origins = fn () => DB::table('leads')->whereIn('id', [$web->id, $byHand->id])->pluck('origin', 'id')->all();

    $migration = require database_path('migrations/2027_09_14_760201_name_web_chat_leads.php');
    $migration->up();
    expect($origins())->toEqual([$web->id => 'web_chat', $byHand->id => 'manual']);
    $migration->down();
    expect($origins())->toEqual([$web->id => 'manual', $byHand->id => 'manual']);
});

it('una persona bloqueada (0.80.0) sigue viendo su chat, pero lo que escribe no reabre ni avisa', function () {
    $token = (string) webChatSend($this, 'Hola')->assertSuccessful()->json('chat_token');
    $chat = webChatConversation($this, $token);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/block")->assertOk()->assertJson(['blocked' => ['scope' => 'here'], 'status' => 'closed']);
    webChatSend($this, '¿Hay alguien?', ['chat_token' => $token])->assertSuccessful();

    expect($chat->refresh())->status->toBe('closed')->unread_count->toBe(0)->blocked_scope->toBe('here')
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->count()))->toBe(2);
});
