<?php

use App\Domain\Inbox\Push\FakePushNotifier;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\VAPID;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/* El aviso de prueba (0.85.0) es del negocio donde se activó: ni otro negocio de la misma persona ni otra persona lo disparan. */
it('la suscripción de un negocio no sirve para probar en otro', function () {
    $this->setUpMessaging();
    $push = FakePushNotifier::install();
    $other = $this->workspaceFor($this->owner);
    $stranger = $this->userWith2fa();
    $this->workspaceFor($stranger, 'Ajeno');
    $sub = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
        'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]];
    $url = fn ($ws): string => "/api/w/{$ws->publicId()}/inbox/push/subscriptions";

    $this->actingAs($this->owner)->postJson($url($this->ws), $sub)->assertCreated();
    $this->postJson($url($other).'/test', $sub)->assertOk()->assertExactJson(['sent' => false, 'active' => false]);
    $this->actingAs($stranger)->postJson($url($this->ws).'/test', $sub)->assertNotFound();
    expect($push->sent)->toBe([])->and(DB::table('push_subscriptions')->count())->toBe(1);
});
