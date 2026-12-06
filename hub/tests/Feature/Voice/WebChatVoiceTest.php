<?php

declare(strict_types=1);

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Understanding\Testing\FakeVoiceSynthesizer;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesis;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\WebChatVoice;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * «🔊 Escuchar» en el chat de la web (0.24.0, docs/diseno/voz.md §3.4): solo con el botón encendido, solo respuestas de
 * la IA que se pueden decir, solo con el token de esa conversación, en caché 24 h y con topes.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Cache::flush();
    $this->owner = $this->userWith2fa(['name' => 'Laura Pérez']);
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.7'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    config(['igr-ai.voice.engine' => 'local', 'igr-ai.voice.daily_limit' => 300]);
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets/{$id}/activate")->assertOk();
    $this->widget = $id;
    $this->settings = ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'persona_name' => 'Sofía', 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false],
        'voice' => ['mode' => 'off', 'voice' => 'elena', 'speed' => 1.1, 'web' => 'button']]));
    $this->voice = FakeVoiceSynthesizer::install();
});

/** El visitante escribe y el agente (de mentira) responde; devuelve el token del chat. */
function voiceWebChat($test, string $reply): string
{
    FakeAiGateway::install()->reply($reply);

    return $test->call('POST', '/p/'.$test->site->public_key.'/chat/messages', [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.2.1',
    ], (string) json_encode(['aid' => 'aid-voz-0001', 'widget_id' => $test->widget, 'chat_token' => null, 'user_token' => null,
        'client_id' => 'c-'.Str::lower((string) Str::ulid()), 'text' => '¿Cuánto cuesta el galón?']))->assertCreated()->json('chat_token');
}

function voiceWebGet($test, string $path, string $ip = '181.50.2.1'): TestResponse
{
    return $test->call('GET', '/p/'.$test->site->public_key.'/'.$path, [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => $ip]);
}

it('marca las respuestas de la IA que se pueden escuchar y sirve su audio solo con el token del chat', function () {
    $token = voiceWebChat($this, 'Claro que sí, *te llega mañana* antes del mediodía 😊');
    $messages = voiceWebGet($this, 'chat/messages?t='.urlencode($token))->assertOk()->json('messages');
    expect($messages[0])->not->toHaveKey('audio')
        ->and($messages[1])->toMatchArray(['from' => 'agent', 'audio' => true]);
    $id = $messages[1]['id'];

    $audio = voiceWebGet($this, "chat/messages/{$id}/audio?t=".urlencode($token))->assertOk();
    expect($audio->headers->get('Content-Type'))->toBe('audio/mp4')
        ->and($audio->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=86400')
        ->and($audio->headers->get('X-Igr-Seconds'))->toBe('2.4')
        ->and($audio->getContent())->toStartWith('ftyp')
        ->and($this->voice->calls)->toBe([['text' => 'Claro que sí, te llega mañana antes del mediodía.', 'voice' => 'elena', 'speed' => 1.1, 'format' => 'm4a']]);

    // La segunda vez sale de la caché: no se vuelve a generar ni gasta cupo.
    voiceWebGet($this, "chat/messages/{$id}/audio?t=".urlencode($token))->assertOk();
    expect($this->voice->calls)->toHaveCount(1);

    // Sin token, con el de otra conversación o con el mensaje del visitante: nada.
    voiceWebGet($this, "chat/messages/{$id}/audio")->assertUnauthorized();
    $other = ChatToken::issue($this->site, 'cnv_'.Str::ulid(), 'aid-otra');
    voiceWebGet($this, "chat/messages/{$id}/audio?t=".urlencode($other))->assertUnauthorized();
    voiceWebGet($this, "chat/messages/{$messages[0]['id']}/audio?t=".urlencode($token))->assertNotFound()->assertJsonPath('error', 'not_found');
});

it('sin el botón, en una respuesta del equipo o casi todo enlace no hay audio; con la voz caída, el motivo', function () {
    $token = voiceWebChat($this, 'Mira el catálogo: https://tienda.co/catalogo/zapatos-de-cuero-para-hombre');
    $cnv = ChatToken::verify($this->site, $token)['cnv'];
    $conversation = ($this->in)(fn () => Conversation::query()->whereKey(substr($cnv, 4))->firstOrFail());
    $link = voiceWebGet($this, 'chat/messages?t='.urlencode($token))->json('messages.1');
    expect($link)->not->toHaveKey('audio');
    voiceWebGet($this, "chat/messages/{$link['id']}/audio?t=".urlencode($token))->assertNotFound()->assertJsonPath('error', 'no_voice');

    // Lo que escribe el equipo no lleva «Escuchar».
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$conversation->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Hola, soy Laura del equipo.'])
        ->assertCreated();
    $team = collect(voiceWebGet($this, 'chat/messages?t='.urlencode($token))->json('messages'))->firstWhere('from', 'person');
    expect($team)->not->toHaveKey('audio');
    voiceWebGet($this, "chat/messages/{$team['id']}/audio?t=".urlencode($token))->assertNotFound();

    // La IA responde algo que se puede decir, pero la voz falla: 503 con el motivo.
    $ai = ($this->in)(fn () => Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')->orderBy('id')->first());
    ($this->in)(fn () => $ai->forceFill(['payload' => ['type' => 'text', 'text' => 'Claro, te llega mañana.']])->save());
    $this->voice->failsWith('timeout');
    voiceWebGet($this, "chat/messages/{$ai->publicId()}/audio?t=".urlencode($token))->assertStatus(503)->assertJsonPath('error', 'timeout');

    // Con el botón apagado, ni la marca ni el audio.
    $this->voice->works();
    ($this->in)(fn () => $this->settings->forceFill(['voice' => ['web' => 'off']])->save());
    expect(collect(voiceWebGet($this, 'chat/messages?t='.urlencode($token))->json('messages'))->pluck('audio')->filter()->all())->toBe([]);
    voiceWebGet($this, "chat/messages/{$ai->publicId()}/audio?t=".urlencode($token))->assertNotFound()->assertJsonPath('error', 'voice_off');
    // Con la voz apagada en la plataforma, tampoco.
    ($this->in)(fn () => $this->settings->forceFill(['voice' => ['web' => 'button']])->save());
    config(['igr-ai.voice.engine' => 'off']);
    voiceWebGet($this, "chat/messages/{$ai->publicId()}/audio?t=".urlencode($token))->assertNotFound()->assertJsonPath('error', 'voice_off');
});

it('genera como mucho 20 audios por hora por conversación y respeta el cupo del día', function () {
    $token = voiceWebChat($this, 'Claro que sí, te llega mañana.');
    $cnv = ChatToken::verify($this->site, $token)['cnv'];
    $ai = ($this->in)(fn () => Message::query()->where('conversation_id', substr($cnv, 4))->where('direction', 'out')->sole());
    $url = "chat/messages/{$ai->publicId()}/audio?t=".urlencode($token);

    for ($i = 0; $i < WebChatVoice::PER_CONVERSATION_HOUR; $i++) {
        RateLimiter::hit('igr-webchat:voice:'.substr($cnv, 4), 3600);
    }
    voiceWebGet($this, $url)->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    expect($this->voice->calls)->toBe([]);

    RateLimiter::clear('igr-webchat:voice:'.substr($cnv, 4));
    config(['igr-ai.voice.daily_limit' => 1]);
    VoiceSynthesis::reserve($this->ws->id);
    voiceWebGet($this, $url)->assertStatus(429)->assertJsonPath('error', 'limit');
    expect($this->voice->calls)->toBe([]);
});
