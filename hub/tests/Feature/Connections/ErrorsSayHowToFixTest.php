<?php

use App\Domain\Intelligence\Ai\Keys\Support\AiKeyMessages;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelFault;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;

/*
 * Los avisos de una conexión que falla dicen qué falta con su nombre, dónde se arregla y qué sigue (0.81.0). La guía de la
 * pantalla (`guides.connections.*`) cuenta los pasos; estos textos son los que quedan guardados en la conexión, el canal
 * o la entrega.
 */

function fixResponse(int $status, array $body): Response
{
    return new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
}

it('un canal sin permiso nombra el permiso que falta en esa empresa', function (string $provider, string $permission) {
    $account = new ChannelAccount(['provider' => $provider]);

    expect(ChannelFault::message($account, ChannelFault::PERMISSION))->toContain($permission);
})->with([
    ['meta_cloud', 'whatsapp_business_messaging'],
    ['meta_messenger', 'pages_messaging'],
    ['meta_instagram', 'instagram_manage_messages'],
    ['resend', 'Full access'],
    ['sendgrid', 'Mail Send'],
    ['infobip', 'sms:message:send'],
]);

it('sin saldo, suspendido o sin dominio: dice dónde se arregla y que después se compruebe la conexión', function (string $fault) {
    $text = ChannelFault::message(new ChannelAccount(['provider' => 'brevo']), $fault);

    expect($text)->toContain('Brevo')->toContain('«Comprobar conexión»')->not->toContain(':provider')->not->toContain('allá');
})->with([ChannelFault::BILLING, ChannelFault::BLOCKED, ChannelFault::DOMAIN]);

it('Meta sin método de pago lleva al Administrador de WhatsApp', function () {
    expect(ChannelFault::message(new ChannelAccount(['provider' => 'meta_cloud']), ChannelFault::BILLING))->toContain('business.facebook.com/wa/manage');
});

it('anuncios: un acceso vencido o sin permiso dice dónde se vuelve a conectar y quién da el acceso', function () {
    $meta = fn (int $code) => (string) ErrorTranslator::meta(fixResponse(400, ['error' => ['code' => $code, 'message' => 'x']]))->message;
    $google = fn (int $status) => (string) ErrorTranslator::google(fixResponse($status, ['error' => ['message' => 'x']]), 'Google Ads')->message;
    $tiktok = fn (int $code) => (string) ErrorTranslator::tiktok(fixResponse(200, ['code' => $code, 'message' => 'x']))->message;

    expect($meta(190))->toContain('Vuelve a conectar Meta en Conexiones')
        ->and($meta(200))->toContain('Quien administra el portafolio')->toContain('píxel')
        ->and($google(401))->toContain('Vuelve a conectar Google en Conexiones')
        ->and($google(403))->toContain('Acceso y seguridad')->toContain('«Estándar»')
        ->and($tiktok(40001))->toContain('«Admin» u «Operator»');
});

it('la clave de IA propia: la página exacta donde se crea o se recarga', function (string $provider, string $keys, string $billing) {
    expect(AiKeyMessages::for($provider, 'auth'))->toContain($keys)
        ->and(AiKeyMessages::for($provider, 'billing'))->toContain($billing);
})->with([
    ['anthropic', 'platform.claude.com/settings/keys', 'platform.claude.com/settings/billing'],
    ['openai', 'platform.openai.com/api-keys', 'platform.openai.com/settings/organization/billing'],
    ['gemini', 'aistudio.google.com/api-keys', 'aistudio.google.com'],
    ['openrouter', 'openrouter.ai/settings/keys', 'openrouter.ai/settings/credits'],
]);

it('Imagina Whats: el permiso que le falta a la clave y dónde se agrega', function () {
    expect((new ImaginaWhatsError('missing_ability', 'x', 403, ['ability' => 'wa.read']))->human())->toContain('wa.read')->toContain('Claves de API');
});
