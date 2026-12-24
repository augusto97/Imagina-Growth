<?php

use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Push\WebPushNotifier;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Avisos con la app cerrada, uno por negocio (0.78.0): el navegador tiene una sola suscripción, y el hub dice en qué
 * negocios está activa.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->other = $this->workspaceFor($this->owner);
    $this->sub = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
        'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]];
    $this->url = fn ($ws): string => "/api/w/{$ws->publicId()}/inbox/push/subscriptions";
    $this->active = fn ($ws, $user = null): bool => $this->actingAs($user ?? $this->owner)->postJson(($this->url)($ws).'/check', ['endpoint' => $this->sub['endpoint']])->assertOk()->json('active');
});

it('el mismo navegador recibe los avisos de cada negocio donde se activan, y se desactivan por separado', function () {
    $this->actingAs($this->owner)->postJson(($this->url)($this->ws), $this->sub)->assertCreated();
    expect(($this->active)($this->ws))->toBeTrue()->and(($this->active)($this->other))->toBeFalse();

    $this->actingAs($this->owner)->postJson(($this->url)($this->other), $this->sub)->assertCreated();
    $this->actingAs($this->owner)->postJson(($this->url)($this->other), $this->sub)->assertCreated(); // otra vez no repite
    expect(($this->active)($this->ws))->toBeTrue()->and(($this->active)($this->other))->toBeTrue()
        ->and(DB::table('push_subscriptions')->count())->toBe(2);

    $this->actingAs($this->owner)->deleteJson(($this->url)($this->ws), ['endpoint' => $this->sub['endpoint']])->assertOk();
    expect(($this->active)($this->ws))->toBeFalse()->and(($this->active)($this->other))->toBeTrue();
});

it('dice con qué llave avisa el hub ahora, también a un navegador que ya no tiene suscripción (0.84.0)', function () {
    config(['services.webpush.public_key' => 'BLlaveDeAhora']);
    $check = fn (array $body) => $this->actingAs($this->owner)->postJson(($this->url)($this->ws).'/check', $body);
    $check(['endpoint' => null])->assertOk()->assertExactJson(['active' => false, 'key' => 'BLlaveDeAhora']);
    $check([])->assertUnprocessable();
    $this->postJson(($this->url)($this->ws), $this->sub)->assertCreated();
    $check(['endpoint' => $this->sub['endpoint']])->assertOk()->assertExactJson(['active' => true, 'key' => 'BLlaveDeAhora']);
});

it('en un computador compartido, quien los activa después deja sin avisos a quien lo usaba antes', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($this->owner)->postJson(($this->url)($this->ws), $this->sub)->assertCreated();
    $this->actingAs($this->owner)->postJson(($this->url)($this->other), $this->sub)->assertCreated();
    $this->actingAs($agent)->postJson(($this->url)($this->ws), $this->sub)->assertCreated();
    expect(DB::table('push_subscriptions')->pluck('user_id')->all())->toBe([$agent->id])
        ->and(($this->active)($this->ws))->toBeFalse()->and(($this->active)($this->ws, $agent))->toBeTrue();
});

it('con dos negocios en el mismo navegador, cada aviso dice de cuál es; con uno, no', function () {
    $this->ws->forceFill(['name' => 'Pinturas del Valle'])->save();
    $sent = [];
    $client = Mockery::mock(WebPush::class);
    $client->shouldReceive('queueNotification')->andReturnUsing(function ($sub, $payload) use (&$sent): void {
        $sent[] = json_decode((string) $payload, true)['title'];
    });
    $client->shouldReceive('flush')->andReturnUsing(fn () => (fn () => yield from [])());
    $notify = fn (string $title) => (new WebPushNotifier($client))->notify($this->ws->id, $this->owner->id, new PushMessage($title, '/w/x/bandeja/cnv_1', 'Hola'));

    $this->actingAs($this->owner)->postJson(($this->url)($this->ws), $this->sub)->assertCreated();
    $notify('Ana Gómez');
    $this->actingAs($this->owner)->postJson(($this->url)($this->other), $this->sub)->assertCreated();
    $notify('Ana Gómez');
    $notify(str_repeat('Muy largo ', 20)); // un título largo se corta antes que el negocio

    expect($sent[0])->toBe('Ana Gómez')->and($sent[1])->toBe('Ana Gómez · Pinturas del Valle')
        ->and($sent[2])->toEndWith(' · Pinturas del Valle')->and(mb_strlen($sent[2]))->toBeLessThanOrEqual(PushMessage::TITLE_MAX);
});

it('el aviso de prueba sale solo al navegador que lo pide (0.85.0)', function () {
    $push = FakePushNotifier::install();
    $laptop = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/otro', 'keys' => $this->sub['keys']];
    $try = fn (array $body, $user = null) => $this->actingAs($user ?? $this->owner)->postJson(($this->url)($this->ws).'/test', $body);

    $try($this->sub)->assertOk()->assertExactJson(['sent' => false, 'active' => false]); // sin activarlos no hay a quién probar
    $this->postJson(($this->url)($this->ws), $this->sub)->assertCreated();
    $this->postJson(($this->url)($this->ws), $laptop)->assertCreated();
    $try($this->sub)->assertOk()->assertExactJson(['sent' => true, 'active' => true]);
    $try($this->sub, $this->addMember($this->ws, WorkspaceRole::Agent))->assertOk()->assertExactJson(['sent' => false, 'active' => false]); // el de otra persona, no
    $try($this->sub, $this->addMember($this->ws, WorkspaceRole::Viewer))->assertForbidden();
    $try([])->assertUnprocessable();

    expect($push->sent)->toHaveCount(1)->and($push->sent[0])->toMatchArray([
        'workspace' => $this->ws->id, 'user' => $this->owner->id, 'title' => 'Así te llegan las notificaciones',
        'url' => "/w/{$this->ws->publicId()}/celular", 'only' => hash('sha256', $this->sub['endpoint']),
    ]);
});

it('si el servicio del navegador no lo recibe lo dice, y una suscripción vencida deja de estar activa', function (int $status, bool $active) {
    $this->actingAs($this->owner)->postJson(($this->url)($this->ws), $this->sub)->assertCreated();
    $this->postJson(($this->url)($this->ws), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/otro', 'keys' => $this->sub['keys']])->assertCreated();
    $queued = [];
    $client = Mockery::mock(WebPush::class);
    $client->shouldReceive('queueNotification')->andReturnUsing(function ($sub) use (&$queued): void {
        $queued[] = $sub->getEndpoint();
    });
    $client->shouldReceive('flush')->andReturnUsing(fn () => (function () use ($status) {
        yield new MessageSentReport(new Request('POST', $this->sub['endpoint']), new Response($status), false, 'no');
    })());
    app()->instance(PushNotifier::class, new WebPushNotifier($client));

    $this->postJson(($this->url)($this->ws).'/test', $this->sub)->assertOk()->assertExactJson(['sent' => false, 'active' => $active]);
    expect($queued)->toBe([$this->sub['endpoint']]);
})->with(['vencida' => [410, false], 'el servicio la rechaza' => [400, true]]);
