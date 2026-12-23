<?php

use App\Domain\Inbox\Jobs\PushInboundMessage;
use App\Domain\Inbox\Jobs\ResendPush;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El aviso del celular cuando el servicio del navegador falla un momento (0.84.0, auditoría C7). Antes hacía una sola llamada:
 * con un 503 el aviso se perdía, no quedaba registro y repetir el trabajo tampoco lo mandaba.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $keys = VAPID::createVapidKeys();
    config(['services.webpush.public_key' => $keys['publicKey'], 'services.webpush.private_key' => $keys['privateKey']]);
    app()->forgetInstance(PushNotifier::class);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Queue::fake([ResendPush::class]);
    // Lo que responde cada servicio, en orden (el último se repite): un código, `null` (sin red) o [código, Retry-After].
    $this->answers = [];
    $this->calls = [];
    Http::fake(function (HttpRequest $request) {
        $host = (string) parse_url($request->url(), PHP_URL_HOST);
        $this->calls[] = $host;
        $list = $this->answers[$host] ?? [201];
        $answer = $list[min(count(array_keys($this->calls, $host, true)), count($list)) - 1];
        if ($answer === null) {
            throw new ConnectionException('cURL error 28');
        }

        return is_array($answer) ? Http::response('', $answer[0], ['Retry-After' => (string) $answer[1]]) : Http::response('', $answer);
    });
    pushRetryDevice($this, 'https://fcm.googleapis.com/fcm/send/celular');
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
        'status' => 'open', 'unread_count' => 1, 'window_expires_at' => now()->addDay()]));
    pushRetrySays($this, '¿Tienen azul?');
});

function pushRetryDevice($test, string $endpoint): PushSubscription
{
    return ($test->in)(fn () => PushSubscription::query()->create(['workspace_id' => $test->ws->id, 'user_id' => $test->owner->id, 'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint),
        'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]]));
}

function pushRetrySays($test, string $text): void
{
    ($test->in)(function () use ($test, $text) {
        (new Message)->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->wa->id, 'conversation_id' => $test->chat->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text]])->save();
    });
}

function pushRetryAlert($test): void
{
    ($test->in)(fn () => (new PushInboundMessage($test->ws->id, $test->chat->id))->handle(app(InboxAlerts::class)));
}

/** El último reintento encolado, como lo correría la cola. */
function pushRetryNext($test): ResendPush
{
    $job = Queue::pushed(ResendPush::class)->last();
    expect($job)->not->toBeNull();
    ($test->in)(fn () => app()->call([$job, 'handle']));

    return $job;
}

it('con un 503 o un corte de red, el aviso se repite y llega una sola vez', function (?int $first) {
    $this->answers = ['fcm.googleapis.com' => [$first, 201]];

    pushRetryAlert($this);
    expect($this->calls)->toHaveCount(1);
    Queue::assertPushed(ResendPush::class, 1);
    expect(Queue::pushed(ResendPush::class)->first()->delay->diffInSeconds(now(), true))->toBeGreaterThan(10.0)->toBeLessThan(20.0);

    pushRetryNext($this);
    expect($this->calls)->toHaveCount(2);
    Queue::assertPushed(ResendPush::class, 1);
    // El segundo también va firmado con las llaves del hub: sin ellas el servicio lo rechaza.
    expect(Http::recorded()->last()[0]->header('Authorization')[0] ?? '')->toStartWith('vapid t=');
    expect(($this->in)(fn () => PushSubscription::query()->first()->last_used_at))->not->toBeNull();

    // Aunque la cola vuelva a correr el del mensaje, no sale otra vez.
    pushRetryAlert($this);
    expect($this->calls)->toHaveCount(2);
})->with([[503], [null]]);

it('con dos equipos solo repite en el que falló', function () {
    pushRetryDevice($this, 'https://updates.push.services.mozilla.com/wpush/v2/computador');
    $this->answers = ['fcm.googleapis.com' => [500, 201]];

    pushRetryAlert($this);
    pushRetryNext($this);

    expect(array_count_values($this->calls))->toEqual(['fcm.googleapis.com' => 2, 'updates.push.services.mozilla.com' => 1]);
});

it('espera lo que pide el servicio, sin pasar de quince minutos', function (int $asked, int $wait) {
    $this->travelTo(now()->startOfSecond());
    $this->answers = ['fcm.googleapis.com' => [[429, $asked]]];

    pushRetryAlert($this);

    expect((int) Queue::pushed(ResendPush::class)->first()->delay->diffInSeconds(now(), true))->toBe($wait);
})->with([[90, 90], [2, 15], [86400, 900]]);

it('si no hay manera, se rinde al cuarto intento y queda registrado sin la dirección', function () {
    $this->answers = ['fcm.googleapis.com' => [503]];
    Log::spy();

    pushRetryAlert($this);
    pushRetryNext($this);
    pushRetryNext($this);
    pushRetryNext($this);

    expect($this->calls)->toHaveCount(4);
    Queue::assertPushed(ResendPush::class, 3);
    Log::shouldHaveReceived('warning')->with('igr.push.failed', Mockery::on(fn (array $ctx) => $ctx['status'] === 503 && $ctx['service'] === 'fcm.googleapis.com'
        && ! str_contains((string) json_encode($ctx), 'celular')))->once();
});

it('un rechazo definitivo no se repite, pero queda registrado', function () {
    $this->answers = ['fcm.googleapis.com' => [403]];
    Log::spy();

    pushRetryAlert($this);

    Queue::assertNotPushed(ResendPush::class);
    Log::shouldHaveReceived('warning')->with('igr.push.failed', Mockery::on(fn (array $ctx) => $ctx['status'] === 403))->once();
});

it('no lo repite si alguien ya leyó el chat, si llegó otro mensaje que ya avisó o si la persona salió del equipo', function (string $why) {
    $this->answers = ['fcm.googleapis.com' => [503, 201]];
    pushRetryAlert($this);
    $job = Queue::pushed(ResendPush::class)->first();
    match ($why) {
        'leído' => ($this->in)(fn () => $this->chat->fresh()->update(['unread_count' => 0])),
        'otro' => (function () {
            pushRetrySays($this, '¿Y en rojo?');
            pushRetryAlert($this);
        })(),
        'salió' => $this->ws->users()->detach($this->owner->id),
    };
    $before = count($this->calls);

    ($this->in)(fn () => app()->call([$job, 'handle']));

    expect($this->calls)->toHaveCount($before);
})->with(['leído', 'otro', 'salió']);

it('los demás avisos del equipo también se repiten, y viajan cifrados en la cola', function () {
    $this->answers = ['fcm.googleapis.com' => [503, 201]];

    expect(($this->in)(fn () => app(PushNotifier::class)->notify($this->ws->id, $this->owner->id, new PushMessage('Ana agendó una cita', '/w/x/agenda', 'Mañana a las 9', 'appointment-1'))))->toBe(0);
    $job = pushRetryNext($this);

    expect($this->calls)->toHaveCount(2)
        ->and($job)->toBeInstanceOf(ShouldBeEncrypted::class);
});
