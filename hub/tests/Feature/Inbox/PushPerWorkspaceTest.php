<?php

use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\WebPushNotifier;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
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
