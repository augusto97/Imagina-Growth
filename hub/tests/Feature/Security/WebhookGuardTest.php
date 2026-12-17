<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/*
 * Auditoría de seguridad (0.67.0, C2 y C3): los avisos con firma mala cuentan por red (`ClientIp`) y, pasado el tope,
 * reciben 429 con `Retry-After` y sin más registro; los avisos firmados nunca pasan por ese límite, aunque lleguen de la
 * misma red (los proveedores comparten IP entre todos los clientes). La validación por GET tiene su límite por red.
 */

beforeEach(function () {
    config(['igr-messaging.meta.app_secret' => 'meta-app-secret', 'igr-messaging.meta.webhook_verify_token' => 'verificar-123']);
});

function wgMeta(object $test, string $ip, bool $signed): TestResponse
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => []]);
    $signature = 'sha256='.hash_hmac('sha256', $body, $signed ? 'meta-app-secret' : 'otra');

    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], $body);
}

it('Meta: la firma mala cuenta por red y pasa a 429; los avisos firmados de esa red siguen entrando', function () {
    for ($i = 0; $i < 60; $i++) {
        wgMeta($this, '203.0.113.20', false)->assertForbidden();
    }
    wgMeta($this, '203.0.113.20', false)->assertStatus(429)->assertHeader('Retry-After')
        ->assertJsonPath('error', 'too_many_requests')
        ->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'Llegaron demasiados avisos seguidos.'));
    wgMeta($this, '203.0.113.20', true)->assertOk()->assertSee('EVENT_RECEIVED');
    // Otra red no se ve afectada.
    wgMeta($this, '198.51.100.20', false)->assertForbidden();
    // Una IPv6 cuenta por su /64: cambiar los últimos bloques no da cupo nuevo.
    for ($i = 1; $i <= 60; $i++) {
        wgMeta($this, '2001:db8:1:2::'.dechex($i), false)->assertForbidden();
    }
    wgMeta($this, '2001:db8:1:2::ffff', false)->assertStatus(429);
});

it('la firma mala deja una sola línea de registro por minuto y red, sin datos del aviso', function () {
    Log::spy();
    for ($i = 0; $i < 5; $i++) {
        wgMeta($this, '203.0.113.21', false)->assertForbidden();
    }
    Log::shouldHaveReceived('warning')->with('igr.webhooks.rejected', ['hook' => 'meta'])->once();
});

it('SES: la firma mala también cuenta por red', function () {
    config(['igr-hooks.bad_per_minute' => 3]);
    for ($i = 0; $i < 3; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.22'])->postJson('/webhooks/ses', ['Type' => 'Notification', 'Message' => '{}'])->assertForbidden();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.22'])->postJson('/webhooks/ses', ['Type' => 'Notification'])->assertStatus(429)->assertHeader('Retry-After');
});

it('la validación por GET de Meta tiene un límite por red y no gasta el de los avisos', function () {
    $verify = fn (string $ip, string $token) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->get('/webhooks/meta?hub_mode=subscribe&hub_verify_token='.$token.'&hub_challenge=123');
    for ($i = 0; $i < 60; $i++) {
        $verify('203.0.113.23', 'adivina-'.$i)->assertForbidden();
    }
    $verify('203.0.113.23', 'verificar-123')->assertStatus(429)->assertHeader('Retry-After');
    $verify('198.51.100.23', 'verificar-123')->assertOk()->assertSee('123');
    wgMeta($this, '203.0.113.23', false)->assertForbidden();
});
