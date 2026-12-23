<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * 0.67.0, auditoría B2: el chat de la web no es un grifo de costos. Un robot no llena la bandeja ni gasta la IA del negocio:
 * topes de conversaciones nuevas por red y sitio, de mensajes por red y conversación, un tope diario propio de la IA del
 * chat y, si el sitio recibe más chats nuevos de lo normal, el chat entra igual pero sin IA. Las herramientas y otras
 * páginas no pueden escribir.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.6'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $api = "/api/w/{$this->ws->publicId()}";
    $this->widget = $this->actingAs($this->owner)->postJson("{$api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$api}/onsite/widgets/{$this->widget}/activate")->assertOk();
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    Queue::fake([RunConversationAgent::class]);
});

function pubChat($test, array $body = [], array $server = []): TestResponse
{
    return $test->call('POST', '/p/'.$test->site->public_key.'/chat/messages', [], [], [], $server + [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.7.7',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36',
    ], json_encode($body + ['aid' => 'aid-'.Str::lower(Str::random(12)), 'widget_id' => $test->widget, 'chat_token' => null, 'user_token' => null,
        'client_id' => 'c-'.Str::lower((string) Str::ulid()), 'text' => 'Hola, ¿tienen envíos?']));
}

it('una herramienta, otra página o el campo trampa no escriben en el chat', function () {
    pubChat($this, [], ['HTTP_USER_AGENT' => 'python-requests/2.32'])->assertStatus(403)->assertJsonPath('error', 'forbidden');
    pubChat($this, [], ['HTTP_USER_AGENT' => ''])->assertStatus(403);
    pubChat($this, [], ['HTTP_ORIGIN' => 'https://otra-pagina.com'])->assertStatus(403);
    pubChat($this, ['website' => 'https://spam.example'])->assertStatus(422);

    expect(($this->in)(fn () => Conversation::query()->count()))->toBe(0);
    pubChat($this)->assertCreated();
});

it('las conversaciones nuevas desde una misma red tienen tope diario por sitio, con Retry-After', function () {
    config(['igr-public.webchat.new_per_network_per_day' => 3]);
    for ($i = 0; $i < 3; $i++) {
        pubChat($this)->assertCreated();
    }
    pubChat($this)->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error', 'rate_limited');
    // Otra red sigue escribiendo.
    pubChat($this, [], ['REMOTE_ADDR' => '190.25.1.1'])->assertCreated();

    expect(($this->in)(fn () => Conversation::query()->count()))->toBe(4);
});

it('pasado el tope de la red, una persona confirma con un toque y su mensaje entra (0.84.0)', function () {
    // Los operadores móviles y las oficinas comparten la dirección de red: la persona que llega de última no espera a mañana.
    config(['igr-public.webchat.new_per_network_per_day' => 2, 'igr-public.webchat.verified_per_network_per_day' => 2]);
    pubChat($this)->assertCreated();
    pubChat($this)->assertCreated();
    $same = ['aid' => 'aid-persona-21', 'client_id' => 'c-persona-21'];
    $ask = pubChat($this, $same)->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    $human = $ask->json('verify');
    expect($human)->toBeString();

    // Un programa que contesta al instante, uno inventado o el de otra red no sirven.
    pubChat($this, $same + ['human' => $human])->assertStatus(429);
    pubChat($this, $same + ['human' => '1764500000.AAAAAAAAAAAAAAAA.'.str_repeat('a', 40)])->assertStatus(429);
    $this->travel(3)->seconds();
    pubChat($this, $same + ['human' => $human], ['REMOTE_ADDR' => '181.50.7.8'])->assertCreated(); // otra red: no lo necesitaba, ni lo gasta
    pubChat($this, ['human' => $human])->assertCreated();
    // Una sola vez.
    pubChat($this, ['human' => $human])->assertStatus(429);

    // Y con su propio tope: ni confirmando se llena la bandeja desde una red.
    $again = pubChat($this)->assertStatus(429)->json('verify');
    $this->travel(3)->seconds();
    pubChat($this, ['human' => $again])->assertCreated();
    expect(pubChat($this)->assertStatus(429)->json('verify'))->toBeNull();
});

it('de fábrica, una red puede abrir 100 chats al día antes de pedir la confirmación', function () {
    expect(config('igr-public.webchat.new_per_network_per_day'))->toBe(100);
});

it('los mensajes por red tienen tope por minuto aunque cada uno invente otro navegador', function () {
    config(['igr-public.webchat.messages_per_network_per_minute' => 4, 'igr-public.webchat.new_per_network_per_day' => 100]);
    for ($i = 0; $i < 4; $i++) {
        pubChat($this)->assertCreated();
    }
    pubChat($this)->assertStatus(429)->assertHeader('Retry-After');
    // Una IPv6 cuenta por su /64.
    config(['igr-public.webchat.messages_per_network_per_minute' => 2]);
    pubChat($this, [], ['REMOTE_ADDR' => '2001:db8:9:9::1'])->assertCreated();
    pubChat($this, [], ['REMOTE_ADDR' => '2001:db8:9:9::2'])->assertCreated();
    pubChat($this, [], ['REMOTE_ADDR' => '2001:db8:9:9:ffff::3'])->assertStatus(429);
});

it('con más chats nuevos de lo normal en el sitio, el chat entra sin IA', function () {
    config(['igr-public.webchat.new_per_site_per_hour' => 2]);
    foreach (['181.50.7.1', '181.50.7.2', '181.50.7.3'] as $ip) {
        pubChat($this, [], ['REMOTE_ADDR' => $ip])->assertCreated();
    }

    Queue::assertPushedTimes(RunConversationAgent::class, 2);
    $flags = ($this->in)(fn () => Message::query()->where('direction', 'in')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Message $m) => [($m->payload['no_ai'] ?? false), ($m->payload['quiet'] ?? false)])->all());
    expect($flags)->toContain([true, true])
        ->and(collect($flags)->filter(fn (array $f) => $f === [false, false])->count())->toBe(2);
});

it('la IA del chat de la web tiene su propio tope diario por conversación', function () {
    config(['igr-public.webchat.ai_turns_per_conversation_per_day' => 2]);
    $token = pubChat($this)->assertCreated()->json('chat_token');
    pubChat($this, ['chat_token' => $token, 'text' => 'Segundo mensaje'])->assertCreated();
    pubChat($this, ['chat_token' => $token, 'text' => 'Tercer mensaje'])->assertCreated();

    Queue::assertPushedTimes(RunConversationAgent::class, 2);
    expect(($this->in)(fn () => Message::query()->where('direction', 'in')->get()->filter(fn (Message $m) => ($m->payload['no_ai'] ?? false) === true)->count()))->toBe(1);
});

it('la IA del chat de la web tiene un tope diario por sitio aparte del tope mensual del negocio', function () {
    config(['igr-public.webchat.ai_turns_per_site_per_day' => 2]);
    foreach (['181.50.8.1', '181.50.8.2', '181.50.8.3'] as $ip) {
        pubChat($this, [], ['REMOTE_ADDR' => $ip])->assertCreated();
    }

    Queue::assertPushedTimes(RunConversationAgent::class, 2);
});
