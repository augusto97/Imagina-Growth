<?php

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\WebChatLive;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Chat de la web en vivo (0.72.0, docs/diseno/chat-web.md §9): consultar sin novedades no toca la base, lo nuevo se ve en
 * la consulta siguiente y, con la conexión abierta, el hub le avisa al navegador sin mandarle ningún dato.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa(['name' => 'Laura Pérez']);
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    $this->widget = $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets/{$this->widget}/activate")->assertOk();
    Http::fake(['127.0.0.1:8080/*' => Http::response('urn:uuid:1')]);

    $sent = $this->call('POST', "/p/{$this->site->public_key}/chat/messages", [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.2.1', 'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ], json_encode(['aid' => 'aid-vivo-0001', 'widget_id' => $this->widget, 'chat_token' => null, 'user_token' => null, 'client_id' => (string) Str::uuid(), 'text' => 'Hola']))->assertCreated();
    $this->token = $sent->json('chat_token');
    $this->cursor = $sent->json('cursor');
    $this->cnv = ChatToken::verify($this->site, $this->token)['cnv'];
    $this->id = PrefixedId::decode(Conversation::ID_PREFIX, $this->cnv);
    $this->poll = fn (array $query = [], ?string $key = null): TestResponse => $this->call('GET', '/p/'.($key ?? $this->site->public_key).'/chat/messages?'.http_build_query(
        $query + ['t' => $this->token, 'after' => $this->cursor, 'v' => 4, 'seen' => 1]), [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.2.1']);
    $this->reply = fn (string $text) => $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->cnv}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $text])->assertCreated();
    /** Las consultas a la base que hizo una función. */
    $this->queries = function (callable $fn): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
});

it('una consulta sin novedades responde lo mismo sin tocar la base, también con un plugin de antes', function (int $version) {
    $first = ($this->poll)(['v' => $version])->assertOk();
    $this->travel(5)->seconds();
    $second = null;
    expect(($this->queries)(function () use (&$second, $version) {
        $second = ($this->poll)(['v' => $version, 'page_url' => 'https://tienda.co/carrito?email=ana@correo.co', 'page_title' => 'Carrito'])->assertOk();
    }))->toBe(0);
    $same = fn (TestResponse $r): array => collect($r->json())->except('live')->all();
    expect($same($second))->toBe($same($first))
        ->and($second->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co')
        ->and($second->headers->get('Cache-Control'))->toContain('no-store');
    // La bandeja sigue viendo al visitante en línea, con su página de ahora.
    $seen = WebChatPresence::lastSeen($this->ws->id, $this->id);
    expect($seen['at'])->toBe(CarbonImmutable::now()->getTimestamp())->and($seen['page']['url'])->toBe('https://tienda.co/carrito');
})->with([3, 4]);

it('lo que cambia se ve en la consulta siguiente: un mensaje, «escribiendo», el cierre y otro cursor', function () {
    ($this->poll)()->assertOk();
    WebChatPresence::typing($this->ws->id, $this->id);
    expect(($this->poll)()->json('typing'))->toBeTrue();
    // «Escribiendo» se apaga solo, aunque la respuesta guardada diga que sí.
    $this->travel(WebChatPresence::TYPING_SECONDS + 1)->seconds();
    expect(($this->poll)()->json('typing'))->toBeFalse();

    ($this->reply)('Sí, a todo el país.');
    $new = ($this->poll)()->assertOk();
    expect(array_column($new->json('messages'), 'text'))->toBe(['Sí, a todo el país.']);
    // Con el cursor de antes se vuelve a pedir lo mismo: nunca «sin novedades».
    expect(($this->poll)()->json('messages'))->toHaveCount(1);

    $after = ['after' => $new->json('cursor')];
    expect(($this->poll)($after)->json('messages'))->toBe([])->and(($this->poll)($after)->json('status'))->toBe('open');
    ($this->in)(fn () => app(UpdateConversation::class)->status(Conversation::query()->findOrFail($this->id), 'closed', $this->owner->id));
    expect(($this->poll)($after)->json('status'))->toBe('closed');
});

it('la respuesta guardada solo sirve con el mismo permiso y la clave del mismo sitio', function () {
    ($this->poll)()->assertOk();
    expect(($this->poll)()->status())->toBe(200)
        ->and(($this->poll)([], 'pk_'.str_repeat('x', 32))->status())->toBe(404)
        ->and(($this->poll)(['t' => $this->token.'0'])->status())->toBe(401);
    $this->travel(31)->days();
    expect(($this->poll)()->status())->toBe(401);
});

it('el límite de consultas por navegador vale igual sin tocar la base', function () {
    foreach (range(1, 40) as $i) {
        ($this->poll)()->assertOk();
    }
    ($this->poll)()->assertStatus(429)->assertHeader('Retry-After');
});

it('con la conexión encendida da la dirección con un permiso solo para esa conversación', function () {
    expect(($this->poll)()->json())->toHaveKey('live')->and(($this->poll)()->json('live'))->toBeNull();
    config()->set('igr-public.webchat.live.enabled', true);
    $this->travel(61)->seconds();
    foreach ([1, 2] as $time) { // la primera consulta y la repetida
        $url = parse_url((string) ($this->poll)()->json('live'));
        parse_str($url['query'], $query);
        [$head, $claims, $signature] = explode('.', $query['authorization']);
        $payload = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);
        expect($url['path'])->toBe('/.well-known/mercure')->and($url['host'])->toBe('localhost')
            ->and($query['topic'])->toBe('urn:igr:chat:'.$this->cnv)
            ->and($payload['mercure'])->toBe(['subscribe' => ['urn:igr:chat:'.$this->cnv]])
            ->and($payload['exp'])->toBe(CarbonImmutable::now()->getTimestamp() + WebChatLive::TTL_SECONDS)
            ->and($signature)->toBe(rtrim(strtr(base64_encode(hash_hmac('sha256', $head.'.'.$claims, WebChatLive::key(), true)), '+/', '-_'), '='));
    }
    // Un plugin de antes no la recibe; con ella abierta no se repite y consulta con calma.
    expect(($this->poll)(['v' => 3])->json())->not->toHaveKey('live')
        ->and(($this->poll)(['live' => 1])->json('live'))->toBeNull()
        ->and(($this->poll)(['live' => 1])->json('poll_ms'))->toBe(15000);
    ($this->reply)('Con gusto.');
    $cursor = ($this->poll)(['live' => 1])->json('cursor');
    expect(($this->poll)(['live' => 1, 'after' => $cursor])->json('poll_ms'))->toBe(60000);
    // Cerrada o quieta más de un día: por consultas.
    $this->travel(25)->hours();
    expect(($this->poll)(['after' => $cursor])->json('live'))->toBeNull();
});

it('avisa sin datos solo a quien tiene la conexión abierta', function () {
    config()->set('igr-public.webchat.live.enabled', true);
    ($this->poll)()->assertOk();
    ($this->reply)('Todavía sin conexión.');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'mercure'));

    ($this->poll)(['live' => 1])->assertOk();
    ($this->reply)('Un dato privado de Ana.');
    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), 'mercure')) {
            return false;
        }
        expect($request->data())->toBe(['topic' => 'urn:igr:chat:'.$this->cnv, 'private' => 'on', 'data' => '1'])
            ->and($request->header('Authorization')[0])->toStartWith('Bearer ')
            ->and($request->body())->not->toContain('Ana');

        return true;
    });
    // En línea entre una consulta y otra, que ahora son cada minuto.
    $this->travel(70)->seconds();
    expect(WebChatPresence::visitor($this->ws->id, $this->id)['online'])->toBeTrue();
    $this->travel(30)->seconds();
    expect(WebChatPresence::visitor($this->ws->id, $this->id)['online'])->toBeFalse();
});

it('si el hub de avisos no responde, el chat sigue por consultas y no se insiste', function () {
    config()->set('igr-public.webchat.live.enabled', true);
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8080/*' => Http::response('', 404)]);
    ($this->poll)(['live' => 1])->assertOk();
    ($this->reply)('Uno.');
    $notices = fn (): int => Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'mercure'))->count();
    expect($notices())->toBe(1)->and(WebChatLive::enabled())->toBeFalse();
    ($this->poll)(['live' => 1])->assertOk();
    ($this->reply)('Dos.');
    expect($notices())->toBe(1);
    $this->travel(61)->seconds();
    expect(WebChatLive::enabled())->toBeTrue();
});
