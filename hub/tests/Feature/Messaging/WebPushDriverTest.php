<?php

use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\PushFixtures;

/*
 * El canal `push` (0.57.0, modulos.md M07): el despachador, SendPolicy (paso 0b: suscripción, horario legal, festivos y
 * topes propios) y el driver `web_push` con `minishlink/web-push` contra el servicio de push falso de `Http::fake`.
 */

uses(PushFixtures::class);

beforeEach(function () {
    $this->pushSetUp();
    // Martes 17 de noviembre de 2026, 10:00 en Bogotá: dentro de la ventana legal.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->ana = $this->pushContact();
    $this->sub = $this->pushSubscription();
    $this->account = ShopperPushAccounts::find($this->site);
});

function pushDispatch($test, array $extra = []): DispatchResult
{
    return app(CurrentWorkspace::class)->run($test->ws->fresh(), fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, array_key_exists('contact', $extra) ? $extra['contact'] : $test->ana->id, Channel::Push, $extra['kind'] ?? MessageKind::Marketing, 'flow',
        sourceId: 'fl_01', idempotencyKey: $extra['key'] ?? null, to: array_key_exists('to', $extra) ? $extra['to'] : $test->sub->publicId(),
        isTest: $extra['test'] ?? false,
        context: ['push' => ($extra['push'] ?? []) + ['title' => '¿Olvidaste algo?', 'body' => 'Tu carrito te espera en Pinturas La 14.',
            'url' => 'https://tienda.co/?igr_cart=abc.def', 'image' => 'https://tienda.co/img/88.jpg', 'ttl' => ShopperPush::CART_TTL, 'topic' => 'cart-ab12cd34']],
    )));
}

/**
 * El servicio de push falso: responde `$status` (o corre `$reply`) a cada aviso. `Http::fake` se registra una sola vez
 * (los registros se suman y gana el primero), así cada prueba puede cambiar la respuesta.
 */
function pushService(int $status = 201, array $headers = [], ?Closure $reply = null): void
{
    static $current = null;
    static $faked = null;
    $current = $reply ?? fn () => Http::response('', $status, $headers);
    if ($faked !== Http::getFacadeRoot()) {
        Http::fake(['fcm.googleapis.com/*' => function ($request) use (&$current) {
            return $current($request);
        }]);
        $faked = Http::getFacadeRoot();
    }
}

/** @return list<HttpRequest> */
function pushRequests(): array
{
    return array_values(array_map(fn (array $pair) => $pair[0], Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'fcm.googleapis.com'))->all()));
}

function pushMessage($test): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->where('channel', 'push')->latest('id')->firstOrFail());
}

function pushPolicy($test, string $bogota, array $extra = []): PolicyDecision
{
    $at = CarbonImmutable::parse($bogota, 'America/Bogota')->utc();

    return app(CurrentWorkspace::class)->run($test->ws->fresh(), function () use ($test, $at, $extra) {
        $channel = $extra['channel'] ?? Channel::Push;
        // Como el despachador: el push va a una suscripción explícita (`to`); el WhatsApp, al contacto.
        $request = new PolicyRequest($test->ws->fresh(), array_key_exists('contact', $extra) ? $extra['contact'] : $test->ana->fresh(), $channel,
            $extra['kind'] ?? MessageKind::Marketing, 'flow', $extra['account'] ?? $test->account, $at, false, $channel === Channel::Push,
            to: $channel === Channel::Push ? ($extra['to'] ?? $test->sub->publicId()) : null);

        return ($extra['reserve'] ?? true) ? app(SendPolicy::class)->checkAndReserve($request) : app(SendPolicy::class)->check($request);
    });
}

function pushBogota(PolicyDecision $d): string
{
    return $d->until?->setTimezone('America/Bogota')->format('Y-m-d H:i') ?? '-';
}

it('201: sale firmado con VAPID del sitio, cifrado en aes128gcm, con TTL, urgencia y tema, y queda enviado', function () {
    pushService(201, ['Location' => 'https://fcm.googleapis.com/fcm/send/msg/0:1234']);
    $result = pushDispatch($this, ['key' => 'flow:prueba:1']);
    expect($result->status)->toBe(DispatchResult::QUEUED);

    $message = pushMessage($this);
    expect($message->status)->toBe('sent')->and($message->provider_message_id)->toBe('https://fcm.googleapis.com/fcm/send/msg/0:1234')
        ->and($message->channel_account_id)->toBe($this->account->id)->and($message->contact_id)->toBe($this->ana->id)
        ->and($message->payload['to'])->toBe($this->sub->publicId())
        ->and($message->payload['push']['title'])->toBe('¿Olvidaste algo?')
        // El enlace va rastreado como en cualquier otro canal.
        ->and($message->payload['push']['url'])->toStartWith('https://go.test/')
        ->and(json_encode($message->payload))->not->toContain('fcm.googleapis.com');

    $requests = pushRequests();
    expect($requests)->toHaveCount(1);
    $request = $requests[0];
    expect($request->url())->toBe($this->sub->endpoint)
        ->and($request->header('Authorization')[0])->toStartWith('vapid t=')
        ->and($request->header('Authorization')[0])->toContain('k='.ShopperPushAccounts::publicKey($this->site))
        ->and($request->header('Content-Encoding')[0])->toBe('aes128gcm')
        ->and($request->header('TTL')[0])->toBe((string) ShopperPush::CART_TTL)
        ->and($request->header('Urgency')[0])->toBe('normal')
        ->and($request->header('Topic')[0])->toBe('cart-ab12cd34')
        // La carga va cifrada: ni el título ni el enlace se leen en el cable.
        ->and($request->body())->not->toContain('Olvidaste')->and($request->body())->not->toContain('go.test');
    expect($this->sub->refresh()->last_sent_at)->not->toBeNull();
});

it('un aviso que esperó más de lo que vale se cierra como vencido y no sale; uno a tiempo sí (0.75.0)', function (int $hours, string $status) {
    // Los avisos que se acumularon cuando nadie atendía `messages:push` no pueden llegarle a nadie de golpe.
    Queue::fake([SendMessageJob::class]);
    pushService(201);
    pushDispatch($this, ['push' => ['ttl' => ShopperPush::DEFAULT_TTL]]);
    $message = pushMessage($this);
    expect($message->status)->toBe('queued');

    $this->travel($hours)->hours();
    app(CurrentWorkspace::class)->run($this->ws->fresh(), fn () => app()->call([new SendMessageJob($this->ws->id, $message->id), 'handle']));

    expect($message->refresh()->status)->toBe($status)->and(count(pushRequests()))->toBe($status === 'sent' ? 1 : 0);
    if ($status === 'failed') {
        expect($message->error_code)->toBe('expired')->and($message->policy_reason)->toBe('expired');
    }
})->with([[25, 'failed'], [3, 'sent']]);

it('404 o 410: la suscripción queda vencida, el mensaje falla y el consentimiento no se toca', function (int $status) {
    pushService($status);
    pushDispatch($this);
    $message = pushMessage($this);
    expect($message->status)->toBe('failed')->and($message->error_code)->toBe('push_expired')
        ->and($this->sub->refresh()->status)->toBe('expired')->and($this->sub->ended_at)->not->toBeNull()
        ->and(collect($this->pushConsentEvents($this->ana))->pluck('action')->all())->toBe(['granted']);
    // Ya no se le manda nada más a esa suscripción.
    expect(pushDispatch($this)->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED);
})->with([404, 410]);

it('429: se aplaza lo que diga Retry-After sin gastar intentos y la cuenta lo anota', function () {
    pushService(429, ['Retry-After' => '120']);
    pushDispatch($this);
    $message = pushMessage($this);
    expect($message->status)->toBe('deferred')->and($message->policy_reason)->toBe('provider_cap')->and($message->error_code)->toBe('push_rate_limited')
        ->and($message->deferred_until?->diffInSeconds(now()->addSeconds(120), true))->toBeLessThan(5)
        ->and((int) ($message->payload['attempts'] ?? 0))->toBe(0)
        ->and($this->sub->refresh()->status)->toBe('active')
        ->and(ShopperPushAccounts::rateLimitedAt($this->ws))->not->toBeNull();

    // Sin Retry-After espera una hora (otro día: el tope propio del día no lo frena).
    $this->travel(1)->days();
    pushService(429);
    pushDispatch($this, ['key' => 'otra', 'push' => ['topic' => null]]);
    expect(pushMessage($this)->deferred_until?->diffInMinutes(now()->addHour(), true))->toBeLessThan(2);
});

it('413: falla como demasiado grande y cuenta la falla en la suscripción', function () {
    pushService(413);
    pushDispatch($this);
    expect(pushMessage($this)->status)->toBe('failed')->and(pushMessage($this)->error_code)->toBe('push_too_large')
        ->and($this->sub->refresh()->failures)->toBe(1)->and($this->sub->status)->toBe('active');
});

it('5xx o la red caída: se reintenta con el reintento normal del envío', function () {
    pushService(503);
    pushDispatch($this);
    $message = pushMessage($this);
    expect($message->status)->toBe('queued')->and($message->error_code)->toBe('push_unavailable')->and($message->payload['attempts'])->toBe(1);

    pushService(reply: fn () => throw new ConnectionException('cURL error 28'));
    $this->travel(1)->days();
    pushDispatch($this, ['key' => 'red']);
    expect(pushMessage($this)->status)->toBe('queued')->and(pushMessage($this)->error_code)->toBe('push_unavailable');
});

it('no llama a un endpoint que no está entre los servicios de push permitidos aunque esté guardado', function () {
    Http::fake();
    $this->sub->forceFill(['endpoint' => 'https://169.254.169.254/latest'])->save();
    pushDispatch($this);
    expect(pushMessage($this)->status)->toBe('failed')->and(pushMessage($this)->error_code)->toBe('push_rejected')
        ->and(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '169.254')))->toHaveCount(0);
});

it('sin suscripción, dada de baja o de otro sitio no sale: push_not_subscribed', function () {
    expect(pushDispatch($this, ['to' => 'sps_01JD0000000000000000000000'])->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED)
        ->and(pushDispatch($this, ['to' => null])->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED);
    ShopperPush::unsubscribe($this->sub, 'off');
    expect(pushPolicy($this, '2026-11-17 10:00:00')->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED)
        ->and(pushDispatch($this)->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED);
    // Una suscripción activa con la cuenta de otro sitio.
    $fresh = $this->pushSubscription(['aid' => 'anon-otra-1']);
    [$other] = $this->connectedSite($this->ws, 'otra.co');
    $otherAccount = $this->pushRun(fn () => ShopperPushAccounts::for($other));
    expect(pushPolicy($this, '2026-11-17 10:00:00', ['to' => $fresh->publicId(), 'account' => $otherAccount, 'contact' => null])->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED);
    expect(Message::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('con una baja de push posterior al permiso no sale; una baja anterior la deja atrás el permiso nuevo', function () {
    $this->pushRun(fn () => app(RecordConsent::class)->handle($this->ws, $this->ana->id, 'push', 'marketing', 'revoked', 'test', null, CarbonImmutable::now()->addMinute()));
    $this->travel(2)->minutes();
    expect(pushPolicy($this, now()->setTimezone('America/Bogota')->format('Y-m-d H:i:s'))->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED);

    // Acepta otra vez en el navegador: el permiso nuevo es posterior a la baja.
    $this->travel(5)->minutes();
    $again = $this->pushSubscription(['aid' => 'anon-ana-12345', 'source' => 'watch']);
    expect(pushPolicy($this, now()->setTimezone('America/Bogota')->format('Y-m-d H:i:s'), ['to' => $again->publicId()])->allowed())->toBeTrue();
});

it('respeta el horario legal de Colombia, los domingos y los festivos, también como utilidad', function () {
    expect(pushPolicy($this, '2026-11-17 10:00:00', ['reserve' => false])->allowed())->toBeTrue();
    $night = pushPolicy($this, '2026-11-17 19:00:00');
    expect($night->reason)->toBe(PolicyDecision::OUTSIDE_HOURS)->and(pushBogota($night))->toBe('2026-11-18 07:00');
    $sunday = pushPolicy($this, '2026-11-22 10:00:00');
    expect($sunday->reason)->toBe(PolicyDecision::SUNDAY)->and(pushBogota($sunday))->toBe('2026-11-23 07:00');
    $holiday = pushPolicy($this, '2026-12-08 10:00:00');
    expect($holiday->reason)->toBe(PolicyDecision::HOLIDAY)->and(pushBogota($holiday))->toBe('2026-12-09 07:00');
    // Un aviso del navegador es marketing aunque venga como utilidad.
    expect(pushPolicy($this, '2026-11-22 10:00:00', ['kind' => MessageKind::Utility])->reason)->toBe(PolicyDecision::SUNDAY)
        ->and(pushPolicy($this, '2026-11-17 10:00:00', ['kind' => MessageKind::Transactional])->reason)->toBe(PolicyDecision::CHANNEL_UNAVAILABLE);

    // El despachador lo aplaza (no lo descarta) y el job vuelve a mirar la ventana.
    $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'America/Bogota'));
    $result = pushDispatch($this);
    expect($result->status)->toBe(DispatchResult::DEFERRED)->and($result->reason)->toBe(PolicyDecision::SUNDAY)
        ->and(Message::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('a quien está reclamando no le sale un aviso de promoción; el de su pedido sí (0.91.0)', function () {
    DB::table('contacts')->where('id', $this->ana->id)->update(['case_open' => 2]);
    expect(pushPolicy($this, '2026-11-17 10:00:00')->reason)->toBe(PolicyDecision::OPEN_CASE)
        ->and(pushPolicy($this, '2026-11-17 10:00:00', ['kind' => MessageKind::Utility])->allowed())->toBeTrue();
});

it('sin contacto usa el país y la zona del negocio', function () {
    $anon = $this->pushSubscription(['aid' => 'anon-sin-nadie-1']);
    expect($anon->contact_id)->toBeNull()
        ->and(pushPolicy($this, '2026-11-17 10:00:00', ['contact' => null, 'to' => $anon->publicId(), 'reserve' => false])->allowed())->toBeTrue()
        ->and(pushPolicy($this, '2026-11-22 10:00:00', ['contact' => null, 'to' => $anon->publicId(), 'reserve' => false])->reason)->toBe(PolicyDecision::SUNDAY);
    pushService(201);
    expect(pushDispatch($this, ['contact' => null, 'to' => $anon->publicId()])->status)->toBe(DispatchResult::QUEUED)
        ->and(pushMessage($this)->contact_id)->toBeNull()->and(pushMessage($this)->status)->toBe('sent');
});

it('topes propios por suscripción: uno al día y tres a la semana', function () {
    expect(pushPolicy($this, '2026-11-17 10:00:00')->allowed())->toBeTrue();
    $second = pushPolicy($this, '2026-11-17 11:00:00');
    expect($second->reason)->toBe(PolicyDecision::FREQUENCY_DAY)->and(pushBogota($second))->toBe('2026-11-18 07:00');
    expect(pushPolicy($this, '2026-11-18 09:00:00')->allowed())->toBeTrue()
        ->and(pushPolicy($this, '2026-11-19 09:00:00')->allowed())->toBeTrue();
    $fourth = pushPolicy($this, '2026-11-20 09:00:00');
    expect($fourth->reason)->toBe(PolicyDecision::FREQUENCY_WEEK)->and(pushBogota($fourth))->toBe('2026-11-23 07:00');
    // Otra suscripción de la misma persona tiene su propio tope.
    $laptop = $this->pushSubscription(['source' => 'watch']);
    expect(pushPolicy($this, '2026-11-20 09:00:00', ['to' => $laptop->publicId()])->allowed())->toBeTrue();
});

it('un aviso que no llegó al servicio de push devuelve su cupo', function () {
    pushService(413);
    pushDispatch($this);
    expect(pushMessage($this)->status)->toBe('failed')
        ->and(pushPolicy($this, '2026-11-17 11:00:00')->allowed())->toBeTrue();
});

it('no gasta el cupo de marketing de WhatsApp ni el de los demás canales lo frena', function () {
    $wa = $this->pushRun(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp',
        'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true]));
    $this->pushRun(function () {
        $this->ana->forceFill(['phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')])->save();
        DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id,
            'channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'granted', 'source' => 'checkout', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    });
    expect(pushPolicy($this, '2026-11-17 10:00:00')->allowed())->toBeTrue()
        // El WhatsApp de marketing del mismo día sigue libre.
        ->and(pushPolicy($this, '2026-11-17 10:30:00', ['channel' => Channel::WhatsApp, 'account' => $wa, 'contact' => Contact::query()->withoutGlobalScopes()->find($this->ana->id)])->allowed())->toBeTrue();
    // Y con el cupo de marketing gastado por el WhatsApp, el push de otra suscripción sale igual.
    $laptop = $this->pushSubscription(['source' => 'watch']);
    expect(pushPolicy($this, '2026-11-17 11:00:00', ['channel' => Channel::WhatsApp, 'account' => $wa])->reason)->toBe(PolicyDecision::FREQUENCY_DAY)
        ->and(pushPolicy($this, '2026-11-17 11:00:00', ['to' => $laptop->publicId()])->allowed())->toBeTrue();
});

it('un aviso que la noche dejó para el otro día gasta el cupo de ese día, y ese día no llega otro (0.84.0)', function () {
    Queue::fake([SendMessageJob::class]);
    pushService(201);
    $work = function (string $at): Message {
        $this->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
        $this->artisan('igr:messages:requeue')->assertSuccessful();
        app(CurrentWorkspace::class)->run($this->ws->fresh(), fn () => app()->call([new SendMessageJob($this->ws->id, pushMessage($this)->id), 'handle']));

        return pushMessage($this);
    };
    $this->travelTo(CarbonImmutable::parse('2026-11-17 18:59:50', 'America/Bogota'));
    pushDispatch($this, ['push' => ['ttl' => ShopperPush::DEFAULT_TTL]]);
    expect($work('2026-11-17 19:00:20')->status)->toBe('deferred')->and($work('2026-11-18 07:00:30')->status)->toBe('sent');

    $again = pushDispatch($this, ['key' => 'flow:otro:1']);
    expect($again->status)->toBe(DispatchResult::DEFERRED)->and($again->reason)->toBe(PolicyDecision::FREQUENCY_DAY)
        ->and($again->until?->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-11-19 07:00');
});
