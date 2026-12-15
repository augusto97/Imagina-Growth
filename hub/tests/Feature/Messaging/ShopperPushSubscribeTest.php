<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Messaging\Push\PushToken;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Recommendations\Models\ProductWatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\VAPID;
use Tests\Feature\Messaging\Support\PushFixtures;

/*
 * Avisos del navegador a compradores (0.57.0, api-connector.md §8.3, cumplimiento.md §10.8): suscribirse desde la tienda,
 * renovar la suscripción (`old_endpoint`), darse de baja desde el aviso y lo que la tienda recibe en `widgets.json` y en
 * `/v1/s/config`.
 */

uses(PushFixtures::class);

beforeEach(function () {
    $this->pushSetUp();
});

it('se suscribe con text/plain y CORS del sitio: 201 {id, token}, endpoint y llaves cifrados y sin el user agent', function () {
    $body = $this->pushBody();
    $res = $this->pushSubscribe($body)->assertCreated();
    expect(array_keys($res->json()))->toBe(['id', 'token'])
        ->and($res->json('id'))->toStartWith('sps_')
        ->and($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co')
        ->and($res->headers->get('Cache-Control'))->toContain('no-store')
        ->and(PushToken::verify($this->site, $res->json('token')))->toBe($res->json('id'));

    $sub = $this->pushRun(fn () => ShopperPush::find($this->ws->id, $res->json('id')));
    expect($sub->endpoint)->toBe($body['endpoint'])->and($sub->keys)->toBe($body['keys'])
        ->and($sub->browser)->toBe('chrome')->and($sub->platform)->toBe('android')->and($sub->source)->toBe('cart')
        ->and($sub->status)->toBe('active')->and($sub->contact_id)->toBeNull()->and($sub->anonymous_id)->toBe('anon-ana-12345')
        // La página sin la consulta ni el ancla; el texto que vio, como prueba del permiso.
        ->and($sub->consent['page_url'])->toBe('https://tienda.co/carrito/')
        ->and($sub->consent['text'])->toContain('¿Te avisamos?');
    $raw = DB::table('shopper_push_subscriptions')->where('id', $sub->id)->first();
    expect($raw->endpoint)->not->toContain('fcm.googleapis.com')->and($raw->keys)->not->toContain($body['keys']['auth'])
        ->and(json_encode($raw))->not->toContain('Pixel 8');

    // La cuenta del sitio quedó creada con llaves VAPID propias, cifradas.
    $account = $this->pushRun(fn () => ChannelAccount::query()->where('provider', 'web_push')->sole());
    expect($account->channel->value)->toBe('push')->and($account->external_id)->toBe($this->site->id)
        ->and($account->config['vapid']['public'])->toBeString()
        ->and(DB::table('channel_accounts')->where('id', $account->id)->value('config'))->not->toContain($account->config['vapid']['private']);
});

it('solo acepta endpoints https de los servicios de push de los navegadores y llaves bien formadas', function (array $override) {
    $this->pushSubscribe($this->pushBody($override))->assertStatus(422)->assertJsonPath('error.code', 'invalid_request');
    expect(DB::table('shopper_push_subscriptions')->count())->toBe(0);
})->with([
    'host ajeno' => [['endpoint' => 'https://evil.example.com/fcm/send/abc']],
    'http' => [['endpoint' => 'http://fcm.googleapis.com/fcm/send/abc']],
    'IP interna' => [['endpoint' => 'https://169.254.169.254/latest/meta-data']],
    'sufijo engañoso' => [['endpoint' => 'https://fcm.googleapis.com.evil.co/send/abc']],
    'con usuario' => [['endpoint' => 'https://user@fcm.googleapis.com/send/abc']],
    'otro puerto' => [['endpoint' => 'https://fcm.googleapis.com:8443/send/abc']],
    'llave corta' => [['keys' => ['p256dh' => 'BAAA', 'auth' => 'AAAAAAAAAAAAAAAAAAAAAA']]],
    'auth de otro largo' => [['keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => 'AAAA']]],
    'fuente desconocida' => [['source' => 'popup']],
    'old_endpoint ajeno' => [['old_endpoint' => 'https://evil.example.com/x']],
]);

it('acepta los servicios de Firefox, Edge en Windows y Safari', function (string $endpoint) {
    $this->pushSubscribe($this->pushBody(['endpoint' => $endpoint]))->assertCreated();
})->with([
    'Firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/gAAAAABk'],
    'Windows' => ['https://wns2-par02p.notify.windows.com/w/?token=BQYAAAB'],
    'Safari' => ['https://web.push.apple.com/QGuQyavXutnMH'],
]);

it('404 sin el push encendido, con un sitio que no es tienda o con una clave desconocida', function () {
    ShopperPush::save($this->ws, ['enabled' => false]);
    $this->pushSubscribe($this->pushBody())->assertNotFound()->assertJsonPath('error.code', 'not_available');
    ShopperPush::save($this->ws, ['enabled' => true]);
    $this->pushSubscribe($this->pushBody(), key: 'pk_'.str_repeat('a', 32))->assertNotFound()->assertJsonPath('error.code', 'unknown_site');
    $this->site->forceFill(['platform' => 'wordpress'])->save();
    $this->pushSubscribe($this->pushBody())->assertNotFound()->assertJsonPath('error.code', 'not_available');
});

it('el mismo endpoint reactiva la suscripción que ya había (una por navegador y sitio)', function () {
    $body = $this->pushBody();
    $first = $this->pushSubscribe($body)->assertCreated()->json('id');
    $sub = $this->pushRun(fn () => ShopperPush::find($this->ws->id, $first));
    ShopperPush::unsubscribe($sub, 'off');

    $again = $this->pushSubscribe(['source' => 'watch', 'keys' => $this->browserKeys()] + $body)->assertCreated()->json('id');
    expect($again)->toBe($first);
    $sub->refresh();
    expect($sub->status)->toBe('active')->and($sub->ended_at)->toBeNull()->and($sub->source)->toBe('watch')
        ->and(DB::table('shopper_push_subscriptions')->count())->toBe(1);
});

it('renovación con old_endpoint: la misma suscripción con el endpoint nuevo, conserva contacto, aid, fuente, prueba y avisos', function () {
    $ana = $this->pushContact();
    $old = $this->pushSubscription(['source' => 'watch']);
    expect($old->contact_id)->toBe($ana->id);
    $grantedAt = $old->consent['granted_at'];
    $watch = $this->pushRun(fn () => ProductWatch::query()->create([
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'contact_id' => null, 'push_subscription_id' => $old->id,
        'external_product_id' => '88', 'kind' => 'back_in_stock', 'channel' => 'push', 'status' => 'active',
    ]));
    $this->travel(3)->days();

    // El service worker renueva: llega con `source: prompt`, sin `aid` y con el endpoint de antes.
    $renewed = $this->pushSubscribe(['endpoint' => 'https://fcm.googleapis.com/fcm/send/nuevo-1', 'keys' => $this->browserKeys(), 'source' => 'prompt',
        'old_endpoint' => $old->endpoint])->assertCreated()->json('id');
    expect($renewed)->toBe($old->publicId());
    $old->refresh();
    expect($old->endpoint)->toBe('https://fcm.googleapis.com/fcm/send/nuevo-1')
        ->and($old->contact_id)->toBe($ana->id)->and($old->anonymous_id)->toBe('anon-ana-12345')
        ->and($old->source)->toBe('watch')->and($old->consent['granted_at'])->toBe($grantedAt)
        ->and($watch->refresh()->push_subscription_id)->toBe($old->id)
        ->and(DB::table('shopper_push_subscriptions')->count())->toBe(1);
    // No es un permiso nuevo: un solo registro de consentimiento.
    expect(collect($this->pushConsentEvents($ana))->pluck('action')->all())->toBe(['granted']);
});

it('renovación hacia un endpoint que ya tenía fila: queda una sola, la de antes, con los avisos de las dos', function () {
    $old = $this->pushSubscription(['source' => 'watch']);
    $newBody = $this->pushBody(['aid' => 'anon-otro-777', 'source' => 'cart']);
    $dup = $this->pushSubscription($newBody);
    $this->pushRun(fn () => ProductWatch::query()->create([
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'push_subscription_id' => $dup->id,
        'external_product_id' => '91', 'kind' => 'price_drop', 'channel' => 'push', 'status' => 'active',
    ]));

    $id = $this->pushSubscribe(['endpoint' => $newBody['endpoint'], 'keys' => $this->browserKeys(), 'source' => 'prompt', 'old_endpoint' => $old->endpoint])
        ->assertCreated()->json('id');
    expect($id)->toBe($old->publicId())
        ->and(ShopperPushSubscription::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$old->id])
        ->and(DB::table('product_watches')->value('push_subscription_id'))->toBe($old->id);
});

it('quien se dio de baja desde el aviso sigue de baja aunque el navegador renueve la suscripción', function () {
    $old = $this->pushSubscription();
    $this->call('POST', "/p/{$this->key}/push/off?t=".$this->pushToken($old), [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertNoContent();
    $endedAt = $old->refresh()->ended_at;

    $this->pushSubscribe(['endpoint' => 'https://fcm.googleapis.com/fcm/send/renovado', 'keys' => $this->browserKeys(), 'source' => 'prompt', 'old_endpoint' => $old->endpoint])->assertCreated();
    $old->refresh();
    expect($old->status)->toBe('unsubscribed')->and($old->ended_at?->equalTo($endedAt))->toBeTrue()
        ->and($old->endpoint)->toBe('https://fcm.googleapis.com/fcm/send/renovado');
});

it('con un contacto en el navegador registra el consentimiento push de marketing con la prueba; sin contacto, al ligarlo', function () {
    // Sin contacto: la prueba queda en la suscripción y no hay consentimiento todavía.
    $sub = $this->pushSubscription(['aid' => 'anon-nuevo-4242']);
    expect($sub->contact_id)->toBeNull()->and(DB::table('consent_events')->where('channel', 'push')->count())->toBe(0);

    // Más tarde ese navegador se vuelve de Ana: el permiso se registra con la fecha y la prueba de cuando aceptó.
    $this->travel(2)->hours();
    $ana = $this->pushContact('anon-nuevo-4242');
    $found = $this->pushRun(fn () => ShopperPush::forContact($ana));
    expect($found->pluck('id')->all())->toBe([$sub->id])->and($sub->refresh()->contact_id)->toBe($ana->id);
    $events = $this->pushConsentEvents($ana);
    expect($events)->toHaveCount(1)->and($events[0]->action)->toBe('granted')->and($events[0]->purpose)->toBe('marketing')
        ->and($events[0]->source)->toBe('push:cart')
        ->and(json_decode((string) $events[0]->evidence, true))->toMatchArray(['subscription' => $sub->publicId(), 'page_url' => 'https://tienda.co/carrito/', 'browser' => 'chrome'])
        ->and(substr((string) $events[0]->occurred_at, 0, 16))->toBe($sub->created_at->utc()->format('Y-m-d H:i'));

    // Con contacto desde el principio: el permiso se registra al suscribirse.
    $leo = $this->pushContact('anon-leo-5555', 'leo@ejemplo.com');
    $this->pushSubscription(['aid' => 'anon-leo-5555', 'source' => 'watch']);
    $consent = $this->pushRun(fn () => ContactConsent::query()->where('contact_id', $leo->id)->where('channel', 'push')->sole());
    expect($consent->status)->toBe('granted')->and($consent->purpose)->toBe('marketing')
        ->and(collect($this->pushConsentEvents($leo))->pluck('source')->all())->toBe(['push:watch']);
});

it('baja con /push/off: 204 siempre, revoca push solo si no le queda otra activa, y no dice si existía', function () {
    $ana = $this->pushContact();
    $phone = $this->pushSubscription();
    $laptop = $this->pushSubscription(['source' => 'watch']);

    // Un token falso o de otro sitio: 204 y nada cambia.
    $this->call('POST', "/p/{$this->key}/push/off?t=falso.".str_repeat('0', 64))->assertNoContent();
    [$otherSite] = $this->connectedSite($this->ws, 'otra.co');
    $this->call('POST', "/p/{$this->key}/push/off?t=".PushToken::issue($otherSite, $phone->publicId()))->assertNoContent();
    expect($phone->refresh()->status)->toBe('active');

    // POST sin cuerpo con ?t= (el botón «No más avisos» del aviso).
    $res = $this->call('POST', "/p/{$this->key}/push/off?t=".$this->pushToken($phone), [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertNoContent();
    expect($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');
    expect($phone->refresh()->status)->toBe('unsubscribed')->and($phone->ended_at)->not->toBeNull()
        ->and(collect($this->pushConsentEvents($ana))->pluck('action')->all())->toBe(['granted']); // le queda el otro navegador (el segundo permiso no cambió el estado)

    // Con `t` en el cuerpo text/plain, y repetirla no hace nada.
    $this->call('POST', "/p/{$this->key}/push/off", [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['t' => $this->pushToken($laptop)]))->assertNoContent();
    $this->call('POST', "/p/{$this->key}/push/off?t=".$this->pushToken($laptop))->assertNoContent();
    $events = $this->pushConsentEvents($ana);
    expect(collect($events)->pluck('action')->all())->toBe(['granted', 'revoked'])
        ->and(end($events)->source)->toBe('push:off');
    $consent = $this->pushRun(fn () => ContactConsent::query()->where('contact_id', $ana->id)->where('channel', 'push')->sole());
    expect($consent->status)->toBe('revoked');
    // Los demás canales no se tocan.
    expect(DB::table('consent_events')->where('contact_id', $ana->id)->where('channel', '!=', 'push')->count())->toBe(0);

    // Clave desconocida: también 204.
    $this->call('POST', '/p/pk_'.str_repeat('b', 32).'/push/off?t=x')->assertNoContent();
});

it('cada navegador tiene hasta cinco activas por sitio y el tope por IP responde 429', function () {
    for ($i = 0; $i < ShopperPush::PER_ANON_MAX + 1; $i++) {
        $this->pushSubscription();
        $this->travel(1)->minutes();
    }
    expect(ShopperPush::activeQuery($this->ws->id)->count())->toBe(ShopperPush::PER_ANON_MAX)
        ->and(DB::table('shopper_push_subscriptions')->where('status', 'unsubscribed')->count())->toBe(1);

    $this->travel(2)->minutes();
    for ($i = 0; $i < 20; $i++) {
        $this->pushSubscribe($this->pushBody(['aid' => 'anon-x-'.$i]))->assertCreated();
    }
    $this->pushSubscribe($this->pushBody(['aid' => 'anon-x-99']))->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
});

it('nunca escribe en el log el endpoint, las llaves ni la llave privada', function () {
    Log::spy();
    $body = $this->pushBody();
    $this->pushSubscribe($body)->assertCreated();
    Log::shouldNotHaveReceived('info', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), $body['keys']['auth']));
    Log::shouldNotHaveReceived('warning', fn ($message, $context = []) => str_contains(json_encode([$message, $context]), 'fcm.googleapis.com'));
});

it('widgets.json trae push (también en el pago) solo con el push encendido y el plugin 0.1.20', function () {
    $push = fn (string $type = 'checkout') => $this->getJson("/p/{$this->key}/widgets.json?page_type={$type}", ['Origin' => 'https://tienda.co'])->assertOk()->json('push');

    $widget = $push();
    expect(array_keys($widget))->toBe(['key', 'ask', 'prompt', 'subscribe'])
        ->and($widget['key'])->toBe($this->pushRun(fn () => ChannelAccount::query()->where('provider', 'web_push')->sole()->config['vapid']['public']))
        ->and($widget['ask'])->toBe(['cart' => true, 'watch' => true])
        ->and(array_keys($widget['prompt']))->toBe(['title', 'body', 'accept', 'dismiss'])
        ->and($widget['subscribe'])->toEndWith("/p/{$this->key}/push/subscribe")
        ->and($push('product'))->not->toBeNull();

    // Sin los avisos de producto por el navegador no se ofrece en «Avísame».
    $this->pushRun(fn () => CommerceSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['watches' => ['enabled' => true, 'channels' => ['email'], 'push_set' => true]]));
    WidgetsCache::bump($this->ws->id);
    expect($push()['ask'])->toBe(['cart' => true, 'watch' => false]);

    $this->site->forceFill(['plugin_version' => '0.1.19'])->save();
    WidgetsCache::bump($this->ws->id);
    expect($push())->toBeNull();
    $this->site->forceFill(['plugin_version' => '0.1.20'])->save();
    ShopperPush::save($this->ws, ['enabled' => false]);
    expect($push())->toBeNull();
});

it('/v1/s/config trae la llave pública VAPID y la versión del service worker con el push encendido', function () {
    $config = $this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->assertOk();
    expect($config->json('onsite.push'))->toBeTrue()
        ->and(array_keys($config->json('push')))->toBe(['public_key', 'sw_version'])
        ->and($config->json('push.public_key'))->toBe(ShopperPushAccounts::publicKey($this->site))
        ->and($config->json('push.sw_version'))->toBe(ShopperPush::SW_VERSION)
        ->and(json_encode($config->json()))->not->toContain('private');

    ShopperPush::save($this->ws, ['enabled' => false]);
    $off = $this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->assertOk();
    expect($off->json('onsite.push'))->toBeFalse()->and($off->json('push'))->toBeNull();
});
