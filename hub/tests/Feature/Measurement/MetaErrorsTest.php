<?php

use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;

/*
 * Errores de Meta (0.69.9): qué se reintenta (límites de peticiones y el bloqueo temporal 368) y los textos de las
 * audiencias personalizadas y de la Conversions API for Business Messaging.
 */

function metaErrorsResponse(int $status, int $code, ?int $sub = null, string $message = 'Error'): Response
{
    $error = array_filter(['message' => $message, 'type' => 'OAuthException', 'code' => $code, 'error_subcode' => $sub], fn ($v) => $v !== null);

    return new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['error' => $error])));
}

it('reintenta los límites de peticiones de Meta y el bloqueo temporal por sus políticas', function (int $code) {
    $r = ErrorTranslator::meta(metaErrorsResponse(400, $code));

    expect($r->status)->toBe(DeliveryResult::RETRY)->and($r->errorCode)->toBe('meta:'.$code);
})->with([4, 17, 32, 341, 613, 368, 80000, 80003, 80004, 80014]);

it('el bloqueo 368 tiene su propio texto y un permiso o un dato inválido no se reintentan', function () {
    expect(ErrorTranslator::meta(metaErrorsResponse(400, 368))->message)->toContain('por sus políticas')
        ->and(ErrorTranslator::meta(metaErrorsResponse(403, 200))->status)->toBe(DeliveryResult::FAILED)
        ->and(ErrorTranslator::meta(metaErrorsResponse(400, 100, null, 'Invalid parameter'))->status)->toBe(DeliveryResult::FAILED);
});

it('audiencias: los términos sin aceptar llevan el enlace de esa cuenta publicitaria y no se reintentan', function (int $code, ?int $sub) {
    $r = ErrorTranslator::metaAudience(metaErrorsResponse(400, $code, $sub), 'act_998877');

    expect($r->status)->toBe(DeliveryResult::FAILED)
        ->and($r->message)->toContain('términos de las audiencias personalizadas')
        ->and($r->message)->toContain('https://business.facebook.com/ads/manage/customaudiences/tos/?act=998877')
        ->and($r->message)->not->toContain('conjunto de datos');
})->with([
    'código' => [1870034, null],
    'subcódigo de 200' => [200, 1870090],
]);

it('audiencias: los términos de las herramientas para negocios, la audiencia muy pequeña y los permisos dicen lo que pasa', function () {
    $tools = ErrorTranslator::metaAudience(metaErrorsResponse(400, 200, 1870092), '998877');
    $small = ErrorTranslator::metaAudience(metaErrorsResponse(400, 100, 1870047));
    $perm = ErrorTranslator::metaAudience(metaErrorsResponse(403, 10));
    $gone = ErrorTranslator::metaAudience(metaErrorsResponse(400, 100, 33));
    $limit = ErrorTranslator::metaAudience(metaErrorsResponse(400, 80003));

    expect($tools->message)->toContain('herramientas para negocios')->and($tools->status)->toBe(DeliveryResult::FAILED)
        ->and($small->message)->toContain('quedaría muy pequeña')->and($small->errorCode)->toBe('meta:100/'.ErrorTranslator::META_AUDIENCE_TOO_SMALL)
        ->and($perm->message)->toContain('cuenta publicitaria')->and($perm->message)->not->toContain('píxel')
        ->and($gone->message)->toContain('ya no existe en Meta')
        ->and($limit->status)->toBe(DeliveryResult::RETRY);
});

it('Business Messaging: sin el permiso whatsapp_business_manage_events dice cómo arreglarlo y no se reintenta', function () {
    $r = ErrorTranslator::metaMessaging(metaErrorsResponse(403, 200, null, 'Requires whatsapp_business_manage_events permission'));
    $limit = ErrorTranslator::metaMessaging(metaErrorsResponse(400, 80008));
    $expired = ErrorTranslator::metaMessaging(metaErrorsResponse(400, 190));

    expect($r->status)->toBe(DeliveryResult::FAILED)
        ->and($r->message)->toBe(ErrorTranslator::messagingPermission())
        ->and($r->message)->toContain('Configuración → Conexiones → WhatsApp')
        ->and($limit->status)->toBe(DeliveryResult::RETRY)
        ->and($expired->status)->toBe(DeliveryResult::FAILED)->and($expired->message)->toContain('Conectar WhatsApp con un clic');
});
