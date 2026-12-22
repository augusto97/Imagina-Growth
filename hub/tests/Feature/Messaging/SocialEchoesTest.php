<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Channels\Drivers\MetaInstagramDriver;
use App\Domain\Messaging\Channels\Drivers\MetaMessengerDriver;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\RecordSocialEchoJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\MetaPageSubscription;
use App\Domain\Messaging\Support\SocialSends;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Lo que el equipo responde desde Instagram, Messenger o Meta Business Suite (0.77.0): entra al chat como respuesta de una
 * persona y pausa a la IA, igual que en WhatsApp. Lo que envía Imagina Growth no se duplica ni la apaga, venga o no el
 * `app_id`, y aunque el aviso de Meta llegue antes que la respuesta de la API.
 */

uses(MessagingFixtures::class);

const ECHO_PAGE = '5551';
const ECHO_IG = '1784';
const ECHO_PSID = '9001';
const ECHO_IGSID = '7001';

beforeEach(function () {
    $this->setUpMessaging();
    config(['igr-connections.meta.app_id' => '1234']);
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    [$this->messenger, $this->instagram] = ($this->in)(fn () => [
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => 'Pinturas La 14',
            'status' => 'active', 'is_default' => true, 'external_id' => ECHO_PAGE, 'config' => ['page_id' => ECHO_PAGE, 'page_access_token' => 'EAAP-token']]),
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@pinturasla14',
            'status' => 'active', 'is_default' => true, 'external_id' => ECHO_IG, 'config' => ['page_id' => ECHO_PAGE, 'ig_user_id' => ECHO_IG, 'page_access_token' => 'EAAP-token']]),
    ]);
    $this->sent = 0;
    $this->onSend = fn (string $mid) => null;
    $this->subscribe = fn (HttpRequest $r) => Http::response($r->method() === 'GET' ? ['data' => [['id' => '1234', 'subscribed_fields' => ['messages', 'feed', 'leadgen']]]] : ['success' => true]);
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/messages')) {
            $mid = 'm_OUT'.++$this->sent;
            ($this->onSend)($mid);

            return Http::response(['recipient_id' => (string) ($r['recipient']['id'] ?? ECHO_IGSID), 'message_id' => $mid]);
        }

        return str_ends_with($path, '/subscribed_apps') ? ($this->subscribe)($r) : Http::response(['first_name' => 'Luisa', 'last_name' => 'Gómez', 'name' => 'Camila Ríos', 'id' => '1']);
    }]);
});

/** Un aviso de Meta firmado: lo que escribe el cliente o, con `$echo`, lo que sale de la página o de la cuenta. */
function echoPost(object $test, string $channel, array $message, bool $echo = true, ?string $customer = null): void
{
    [$owner, $customer, $object] = $channel === 'instagram' ? [ECHO_IG, $customer ?? ECHO_IGSID, 'instagram'] : [ECHO_PAGE, $customer ?? ECHO_PSID, 'page'];
    $body = (string) json_encode(['object' => $object, 'entry' => [['id' => $owner, 'time' => now()->getTimestampMs(), 'messaging' => [[
        'sender' => ['id' => $echo ? $owner : $customer], 'recipient' => ['id' => $echo ? $customer : $owner], 'timestamp' => now()->getTimestampMs(),
        'message' => $message + ($echo ? ['is_echo' => true] : []),
    ]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** El cliente escribió y la IA atiende sola ese chat. */
function echoChat(object $test, string $channel): Conversation
{
    echoPost($test, $channel, ['mid' => 'm_IN1', 'text' => '¿Tienen pintura azul?'], echo: false);

    return ($test->in)(function () use ($test, $channel): Conversation {
        $c = Conversation::query()->where('channel_account_id', $test->{$channel}->id)->sole();
        $c->forceFill(['ai_mode' => 'auto'])->save();

        return $c;
    });
}

/** @return Collection<int, Message> */
function echoOut(object $test)
{
    return ($test->in)(fn () => Message::query()->where('direction', 'out')->orderBy('id')->get());
}

function echoDispatch(object $test, Conversation $c, array $context = ['text' => 'Sí, tenemos azul'], string $key = 'agent:1'): void
{
    ($test->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($test->ws->id, $c->contact_id,
        ChannelAccount::query()->findOrFail($c->channel_account_id)->channel, MessageKind::Service, 'inbox', context: $context, idempotencyKey: $key, channelAccountId: $c->channel_account_id)));
}

it('lo que el equipo responde desde la app entra como respuesta de una persona y pausa a la IA', function (string $channel, array $app, string $label) {
    $chat = echoChat($this, $channel);
    $this->travel(3)->minutes();
    $calls = $this->sent;
    echoPost($this, $channel, ['mid' => 'm_TEAM', 'text' => 'Sí, el galón está en $141.000'] + $app);
    echoPost($this, $channel, ['mid' => 'm_TEAM', 'text' => 'Sí, el galón está en $141.000'] + $app); // Meta reintenta

    $out = echoOut($this);
    expect($out)->toHaveCount(1)->and($out[0]->source_type)->toBe('business_app')->and($out[0]->conversation_id)->toBe($chat->id)
        ->and($out[0]->payload['text'])->toBe('Sí, el galón está en $141.000')->and($out[0]->sent_at)->toBeNull()
        ->and($this->sent)->toBe($calls);
    $chat->refresh();
    expect($chat->awaiting_since)->toBeNull()->and($chat->unread_count)->toBe(0)->and($chat->first_response_seconds)->toBe(180)
        ->and($chat->ai_mode)->toBe('off')->and($chat->ai_hold)->toBe('team')->and($chat->ai_resume_at)->not->toBeNull();

    $detail = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}")->assertOk();
    expect(collect($detail->json('messages'))->last()['author'])->toBe(['kind' => 'phone', 'name' => "Desde {$label}"])
        ->and(collect($detail->json('events'))->firstWhere('kind', 'ai_mode')['actor'])->toBe(['kind' => 'phone', 'name' => $label]);
})->with([
    'Messenger, con el app_id de la bandeja de Meta' => ['messenger', ['app_id' => 26390203743090], 'Messenger'],
    'Instagram, sin app_id' => ['instagram', [], 'Instagram'],
]);

it('el eco de lo que envía Imagina Growth no se duplica ni pausa a la IA, con o sin app_id', function (string $channel) {
    $chat = echoChat($this, $channel);
    echoDispatch($this, $chat);
    $this->travel(1)->minutes();
    echoPost($this, $channel, ['mid' => 'm_OUT1', 'text' => 'Sí, tenemos azul']);
    echoPost($this, $channel, ['mid' => 'm_OTRO', 'text' => 'Enviado por la misma app', 'app_id' => 1234]);

    // El pie de un archivo sale como otro mensaje y su ID no queda en `messages`.
    echoDispatch($this, $chat, ['text' => 'El azul', 'media' => ['type' => 'image', 'url' => 'https://cdn.test/azul.jpg']], 'agent:2');
    expect($this->sent)->toBe(3);
    $this->travel(1)->minutes();
    echoPost($this, $channel, ['mid' => 'm_OUT3', 'text' => 'El azul']);

    // La respuesta privada a un comentario.
    $driver = app($channel === 'instagram' ? MetaInstagramDriver::class : MetaMessengerDriver::class);
    ($this->in)(fn () => $driver->privateReply($this->{$channel}, '5551_77', 'Te escribo por aquí'));
    echoPost($this, $channel, ['mid' => 'm_OUT4', 'text' => 'Te escribo por aquí']);

    expect(echoOut($this)->pluck('source_type')->all())->toBe(['inbox', 'inbox'])->and($chat->refresh()->ai_mode)->toBe('auto');
})->with(['messenger', 'instagram']);

it('si el eco llega antes que la respuesta de la API, espera: el nuestro no entra y el del equipo sí', function () {
    Queue::fake([RecordSocialEchoJob::class]);
    $chat = echoChat($this, 'instagram');
    $this->travel(1)->minutes();
    $this->onSend = function (string $mid): void {
        echoPost($this, 'instagram', ['mid' => $mid, 'text' => 'Sí, tenemos azul']);
        echoPost($this, 'instagram', ['mid' => 'm_TEAM', 'text' => 'Hola, soy Andrea']);
        echoPost($this, 'instagram', ['mid' => 'm_TEAM2', 'text' => 'A otra persona'], customer: '7002'); // no espera
    };
    echoDispatch($this, $chat);
    expect(echoOut($this)->pluck('provider_message_id')->all())->toEqualCanonicalizing(['m_OUT1', 'm_TEAM2'])->and($chat->refresh()->ai_mode)->toBe('auto');

    $jobs = Queue::pushed(RecordSocialEchoJob::class);
    expect($jobs)->toHaveCount(2)->and($jobs[0]->delay->getTimestamp())->toBe(now()->addSeconds(SocialSends::WAIT)->getTimestamp())
        // Más que lo que el envío espera a Meta.
        ->and(SocialSends::WAIT)->toBeGreaterThan(20);
    $this->travel(SocialSends::WAIT)->seconds();
    ($this->in)(fn () => $jobs->each(fn (RecordSocialEchoJob $job) => app()->call([$job, 'handle'])));
    expect(echoOut($this)->pluck('provider_message_id')->all())->toEqualCanonicalizing(['m_OUT1', 'm_TEAM', 'm_TEAM2'])->and($chat->refresh()->ai_mode)->toBe('off');
});

it('una respuesta automática de Meta entra sin pausar a la IA ni contar como respuesta', function () {
    $chat = echoChat($this, 'messenger');
    $this->travel(2)->seconds();
    echoPost($this, 'messenger', ['mid' => 'm_AUTO', 'text' => 'Gracias por escribirnos. Te respondemos pronto.', 'app_id' => 26390203743090]);

    $chat->refresh();
    expect(echoOut($this))->toHaveCount(1)->and($chat->ai_mode)->toBe('auto')->and($chat->awaiting_since)->not->toBeNull()->and($chat->first_response_seconds)->toBeNull();
    $detail = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}")->assertOk();
    expect(collect($detail->json('messages'))->last()['author']['kind'])->toBe('auto');

    // El cliente escribe otra vez y una persona le contesta enseguida: no es automática, esperaba desde antes.
    $this->travel(40)->seconds();
    echoPost($this, 'messenger', ['mid' => 'm_IN2', 'text' => '¿Hola?'], echo: false);
    $this->travel(2)->seconds();
    echoPost($this, 'messenger', ['mid' => 'm_TEAM', 'text' => 'Hola, soy Andrea', 'app_id' => 26390203743090]);
    expect($chat->refresh()->ai_mode)->toBe('off')->and($chat->awaiting_since)->toBeNull()
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'message')->pluck('actor')->all()))->toBe(['auto', 'business_app']);
});

it('las fotos que manda el equipo se bajan, una por mensaje', function () {
    Storage::fake(InboxMedia::DISK);
    config(['igr.webhooks.allow_private_urls' => true]);
    Http::fake(['cdn.test/*' => Http::response('JPEG-DE-META', 200, ['Content-Type' => 'image/jpeg'])]);
    echoChat($this, 'instagram');
    $this->travel(1)->minutes();
    echoPost($this, 'instagram', ['mid' => 'm_FOTOS', 'attachments' => [
        ['type' => 'image', 'payload' => ['url' => 'https://cdn.test/1.jpg']], ['type' => 'image', 'payload' => ['url' => 'https://cdn.test/2.jpg']],
    ]]);
    $files = ($this->in)(fn () => MessageAttachment::query()->get());
    expect(echoOut($this)->pluck('provider_message_id')->all())->toBe(['m_FOTOS', 'm_FOTOS#2'])
        ->and($files)->toHaveCount(2)->and($files->pluck('disk_path')->filter())->toHaveCount(2)->and($files[0]->mime)->toBe('image/jpeg');
});

it('a quien no estaba en la plataforma le abre el chat si escribió el equipo, no si fue otra app; una cuenta desconectada no recibe', function () {
    echoPost($this, 'messenger', ['mid' => 'm_BOT', 'text' => 'Promo de otra app', 'app_id' => 998877], customer: '9100');
    echoPost($this, 'messenger', ['mid' => 'm_SELF', 'text' => 'Prueba', 'is_self' => true], customer: '9101');
    expect(($this->in)(fn () => [Conversation::query()->count(), Contact::query()->count()]))->toBe([0, 1]);

    echoPost($this, 'messenger', ['mid' => 'm_NEW', 'text' => 'Hola, te escribo de Pinturas La 14', 'app_id' => 26390203743090], customer: '9102');
    $contactId = ($this->in)(fn () => ContactIdentity::query()->where('type', 'messenger_psid')->where('value', ECHO_PAGE.':9102')->value('contact_id'));
    $chat = ($this->in)(fn () => Conversation::query()->sole());
    expect($chat->contact_id)->toBe($contactId)->and($chat->workspace_id)->toBe($this->ws->id)->and($chat->window_expires_at)->toBeNull();

    $this->messenger->forceFill(['status' => 'disconnected'])->save();
    echoPost($this, 'messenger', ['mid' => 'm_OFF', 'text' => 'Hola'], customer: '9102');
    expect(echoOut($this))->toHaveCount(1);
});

it('las páginas ya conectadas se suscriben solas a message_echoes, una vez y sin perder lo que tenían', function () {
    $posts = fn () => Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/subscribed_apps'));
    Artisan::call('igr:messenger:echoes');
    // Una sola llamada: Instagram no la necesita (sus ecos llegan con `messages`).
    expect($posts())->toHaveCount(1)->and(explode(',', (string) $posts()->first()[0]['subscribed_fields']))->toContain('message_echoes', 'messages', 'feed', 'leadgen')
        ->and(($this->in)(fn () => $this->messenger->refresh())->config['echoes']['subscribed'])->toBeTrue()->and($this->messenger->config['page_access_token'])->toBe('EAAP-token');
    $this->travel(2)->days();
    Artisan::call('igr:messenger:echoes');
    expect($posts())->toHaveCount(1);
});

it('si Meta no acepta los ecos, la página conserva lo demás y se vuelve a intentar al día siguiente', function () {
    $this->subscribe = fn (HttpRequest $r) => match (true) {
        $r->method() === 'GET' => Http::response(['data' => []]),
        str_contains((string) $r['subscribed_fields'], 'message_echoes') => Http::response(['error' => ['code' => 100, 'message' => 'Param subscribed_fields must be one of…']], 400),
        default => Http::response(['success' => true]),
    };
    $result = MetaPageSubscription::ensure(ECHO_PAGE, 'EAAP-token');
    expect($result['ok'])->toBeTrue()->and($result['fields'])->toContain('messages', 'feed', 'leadgen')->and($result['missing'])->toContain('message_echoes')
        // Conectar Messenger no falla por esto.
        ->and(app(MetaMessengerDriver::class)->subscribePage(ECHO_PAGE, 'EAAP-token'))->toBeNull();

    $count = fn () => Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST')->count();
    Artisan::call('igr:messenger:echoes');
    $after = $count();
    expect(($this->in)(fn () => $this->messenger->refresh())->config['echoes']['subscribed'])->toBeFalse();
    Artisan::call('igr:messenger:echoes');
    expect($count())->toBe($after);
    $this->travel(25)->hours();
    Artisan::call('igr:messenger:echoes');
    expect($count())->toBeGreaterThan($after);
});
