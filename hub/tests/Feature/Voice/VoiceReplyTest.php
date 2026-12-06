<?php

declare(strict_types=1);

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Understanding\Testing\FakeVoiceSynthesizer;
use App\Domain\Inbox\Understanding\Voice\VoiceReply;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * La respuesta del agente en nota de voz (0.24.0, docs/diseno/voz.md §2 «Bandeja» y §3.3): la bandeja la muestra con lo
 * que dijo y cuánto dura, o dice por qué salió por escrito.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    config(['igr-ai.voice.engine' => 'local', 'igr-ai.voice.daily_limit' => 300, 'igr-messaging.meta.graph_version' => 'v99.0']);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = $this->wa;
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $this->chat = "{$this->api}/inbox/conversations/{$this->conversation->publicId()}";
    $this->voice = FakeVoiceSynthesizer::install();
});

/** @param array<string, mixed> $payload */
function voiceMessage($test, string $direction, array $payload): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.Str::random(12), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
        'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => $payload, 'conversation_id' => $test->conversation->id,
    ]));
}

it('la bandeja muestra lo que dijo la voz y por qué una respuesta salió por escrito', function () {
    voiceMessage($this, 'in', ['type' => 'audio', 'voice' => ['spoken' => 'no se muestra en un entrante']]);
    $spoken = voiceMessage($this, 'out', ['type' => 'audio', 'voice' => ['text' => 'Claro, cuesta $85.000.', 'spoken' => 'Claro, cuesta ochenta y cinco mil pesos.', 'voice' => 'aldo', 'seconds' => 2.437]]);
    $written = voiceMessage($this, 'out', ['type' => 'text', 'text' => 'Claro, cuesta $85.000.', 'voice_failed' => 'timeout']);
    $plain = voiceMessage($this, 'out', ['type' => 'text', 'text' => 'Hola']);

    $messages = collect($this->actingAs($this->owner)->getJson($this->chat)->assertOk()->json('messages'))->keyBy('id');

    expect($messages[$spoken->publicId()]['voice'])->toBe(['spoken' => 'Claro, cuesta ochenta y cinco mil pesos.', 'voice' => 'aldo', 'seconds' => 2.4])
        ->and($messages[$spoken->publicId()]['voice_failed'])->toBeNull()
        ->and($messages[$written->publicId()]['voice'])->toBeNull()
        ->and($messages[$written->publicId()]['voice_failed'])->toBe('timeout')
        ->and($messages[$plain->publicId()]['voice'])->toBeNull()
        ->and($messages[$plain->publicId()]['voice_failed'])->toBeNull()
        ->and($messages->firstWhere('direction', 'in')['voice'])->toBeNull();
});

it('prepara la nota de voz: lo que se dice en palabras, OGG/Opus para WhatsApp y el archivo para enviarlo', function () {
    $reply = 'Claro, el galón cuesta $85.000 y te llega mañana.';
    $result = ($this->in)(fn () => app(VoiceReply::class)->prepare($this->ws, $this->account, $reply, 'elena', 1.1));

    expect($result->status)->toBe('voice')
        ->and($result->writtenToo())->toBeFalse()
        ->and($this->voice->calls)->toBe([['text' => 'Claro, el galón cuesta ochenta y cinco mil pesos y te llega mañana.', 'voice' => 'elena', 'speed' => 1.1, 'format' => 'ogg_opus']])
        ->and($result->path)->toStartWith("inbox/{$this->ws->id}/out/")->toEndWith('.ogg')
        ->and(Storage::disk(InboxMedia::DISK)->get((string) $result->path))->toStartWith('OggS')
        ->and($result->payload($reply))->toBe(['text' => $reply, 'spoken' => 'Claro, el galón cuesta ochenta y cinco mil pesos y te llega mañana.', 'voice' => 'elena', 'seconds' => 2.4]);
    $media = $result->media();
    expect($media)->toMatchArray(['type' => 'audio', 'filename' => 'nota-de-voz.ogg', 'voice' => true])
        ->and($media['url'] ?? '')->toStartWith('https://')->toContain('/m/')->not->toContain($this->ws->id);
    // El proveedor lo baja con la firma.
    expect($this->get((string) ($media['url'] ?? ''))->assertOk()->streamedContent())->toStartWith('OggS');

    // Con un enlace, también por escrito; un proveedor que no es WhatsApp pide m4a.
    $linked = ($this->in)(fn () => app(VoiceReply::class)->prepare($this->ws, $this->account, 'Claro que sí, puedes pagar con tarjeta o PSE aquí: https://tienda.co/pagar/123'));
    expect($linked->status)->toBe('voice')->and($linked->writtenToo())->toBeTrue()
        ->and(VoiceReply::formatFor('imagina_whats'))->toBe('ogg_opus')
        ->and(VoiceReply::formatFor('meta_messenger'))->toBe('m4a');
});

it('sin voz cuando la respuesta se lee mejor o el número no manda audio, y con el motivo cuando la voz falla', function () {
    $prepare = fn (string $reply, ?ChannelAccount $account = null) => ($this->in)(fn () => app(VoiceReply::class)->prepare($this->ws, $account ?? $this->account, $reply));

    // Casi todo enlace: por escrito, sin aviso.
    $text = $prepare('https://tienda.co/catalogo/zapatos-de-cuero-para-hombre');
    expect($text->status)->toBe('text')->and($text->writtenToo())->toBeTrue()->and($text->media())->toBeNull();
    // Zender, Messenger e Instagram no mandan archivos: por escrito.
    $zender = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender',
        'display_name' => 'Zender', 'status' => 'active', 'external_id' => 'z-1', 'config' => ['url' => 'https://zender.test', 'secret' => 'x', 'device' => '1']]));
    $messenger = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
        'display_name' => 'Página', 'status' => 'active', 'external_id' => 'PAGE-1', 'config' => ['page_id' => 'PAGE-1', 'access_token' => 'EAAP-prueba']]));
    expect($prepare('Claro, te llega mañana.', $zender)->reason)->toBe('no_audio')
        ->and($prepare('Claro, te llega mañana.', $messenger)->reason)->toBe('no_audio')
        ->and($this->voice->calls)->toBe([]);

    // Apagada en la plataforma, sin cupo o con el servicio caído: `failed` con el motivo, y sale el texto.
    config(['igr-ai.voice.engine' => 'off']);
    expect($prepare('Claro, te llega mañana.')->reason)->toBe('unavailable');
    config(['igr-ai.voice.engine' => 'local', 'igr-ai.voice.daily_limit' => 1]);
    expect($prepare('Claro, te llega mañana.')->status)->toBe('voice')
        ->and($prepare('Claro, te llega mañana.')->reason)->toBe('limit');
    config(['igr-ai.voice.daily_limit' => 0]);
    $this->voice->failsWith('timeout');
    $failed = $prepare('Claro, te llega mañana.');
    expect($failed->status)->toBe('failed')->and($failed->reason)->toBe('timeout')->and($failed->writtenToo())->toBeTrue()->and($failed->payload('x'))->toBeNull();
});

it('Meta recibe la nota de voz con `voice`', function () {
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.VOZ']]])]);
    $result = app(MetaCloudDriver::class)->send($this->account, new OutgoingMessage('msg_voz', '+573001234567', false, text: 'no va como pie',
        media: ['type' => 'audio', 'url' => 'https://growth.test/m/x/nota-de-voz.ogg', 'voice' => true]));
    $sent = collect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/1111/messages')))->last()[0];

    expect($result->ok)->toBeTrue()
        ->and($sent['type'])->toBe('audio')
        ->and($sent['audio'])->toBe(['link' => 'https://growth.test/m/x/nota-de-voz.ogg', 'voice' => true]);
});
