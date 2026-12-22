<?php

use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Conversions\Platforms\DataManagerTarget;
use App\Domain\Measurement\Conversions\Platforms\Ga4Target;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Support\UserDataHasher;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\MeasurementFixtures;

/*
 * Google, medición (0.69.8), según la documentación vigente de la Data Manager API, Google Ads y el Measurement
 * Protocol de GA4: los errores se leen en sus detalles, la dirección solo va completa, un evento sin datos para reconocer
 * a la persona no se envía, un Gmail va sin puntos, GA4 no recibe un session_id que no sea suyo ni eventos de más de
 * 72 horas, y un token que Google no dio por una caída se reintenta. Todo con Http::fake.
 */

uses(MeasurementFixtures::class);

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
});

/** Una respuesta de error de Google con su cuerpo. */
function googleError(int $status, array $error): Response
{
    return new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['error' => $error])));
}

function googleInput(array $overrides = []): ConversionInput
{
    return new ConversionInput(...$overrides + [
        'workspaceId' => 'W', 'siteId' => 'S', 'event' => 'order.paid', 'eventId' => 'e-1', 'occurredAt' => now()->getTimestamp(), 'sourceUrl' => null,
        'referrer' => null, 'ip' => null, 'userAgent' => null, 'contactId' => 'C1', 'anonymousId' => 'anon-1', 'sessionId' => null, 'defaultCountry' => 'CO',
        'value' => '1000.00', 'currency' => 'COP', 'orderId' => '1234',
    ]);
}

it('lee el motivo de Google en los detalles del error y dice qué hacer', function () {
    $info = fn (string $reason) => ['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $reason, 'domain' => 'datamanager.googleapis.com', 'metadata' => ['requestId' => 't-1']];
    $violation = fn (string $reason, string $field = 'events[0]', string $description = 'x') => ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => $field, 'description' => $description, 'reason' => $reason]]];
    $generic = 'There was a problem with the request.';

    // La API sin activar en el proyecto de la plataforma: se reintenta mientras alguien la activa.
    $r = ErrorTranslator::google(googleError(403, ['code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Data Manager API has not been used', 'details' => [$info('SERVICE_DISABLED')]]), 'Data Manager');
    expect($r->status)->toBe(DeliveryResult::RETRY)->and($r->errorCode)->toBe('google:SERVICE_DISABLED')->and($r->message)->toContain('APIs y servicios → Biblioteca');

    // Los términos de Customer Match o de las conversiones mejoradas sin aceptar.
    $r = ErrorTranslator::google(googleError(400, ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => $generic, 'details' => [$info('INVALID_ARGUMENT'), $violation('TERMS_AND_CONDITIONS_NOT_SIGNED')]]), 'Data Manager');
    expect($r->status)->toBe(DeliveryResult::FAILED)->and($r->errorCode)->toBe('google:TERMS_AND_CONDITIONS_NOT_SIGNED')->and($r->message)->toContain('Customer Match');
    $r = ErrorTranslator::google(googleError(400, ['status' => 'INVALID_ARGUMENT', 'message' => $generic, 'details' => [$violation('DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED')]]), 'Data Manager');
    expect($r->message)->toContain('Conversiones mejoradas');

    // Una acción recién creada se reintenta; una de otro tipo dice cuál elegir.
    $r = ErrorTranslator::google(googleError(400, ['status' => 'INVALID_ARGUMENT', 'message' => $generic, 'details' => [$violation('CONVERSION_ACTION_TOO_RECENTLY_CREATED')]]), 'Data Manager');
    expect($r->status)->toBe(DeliveryResult::RETRY);
    $r = ErrorTranslator::google(googleError(400, ['status' => 'INVALID_ARGUMENT', 'message' => $generic, 'details' => [$violation('INVALID_CONVERSION_ACTION_TYPE')]]), 'Data Manager');
    expect($r->status)->toBe(DeliveryResult::FAILED)->and($r->message)->toContain('«Sitio web»');

    // Lo demás muestra el campo y la descripción, no el mensaje genérico.
    $r = ErrorTranslator::google(googleError(400, ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => $generic, 'details' => [
        $info('INVALID_ARGUMENT'), $violation('INVALID_NUMBER_FORMAT', 'destinations[0].login_account.account_id', 'String is not a valid number.'),
    ]]), 'Data Manager');
    expect($r->errorCode)->toBe('google:INVALID_ARGUMENT')->and($r->message)->toContain('destinations[0].login_account.account_id: String is not a valid number.')
        ->and($r->message)->not->toContain($generic);

    // Google Ads trae sus errores en GoogleAdsFailure.
    $r = ErrorTranslator::google(googleError(400, ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Request contains an invalid argument.', 'details' => [
        ['@type' => 'type.googleapis.com/google.ads.googleads.v26.errors.GoogleAdsFailure', 'errors' => [['errorCode' => ['rangeError' => 'TOO_HIGH'], 'message' => 'Too high.']]],
    ]]), 'Google Ads');
    expect($r->message)->toContain('Too high.');

    // Un permiso que no se dio al conectar.
    $r = ErrorTranslator::google(googleError(403, ['status' => 'PERMISSION_DENIED', 'message' => 'insufficient', 'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'ACCESS_TOKEN_SCOPE_INSUFFICIENT']]]), 'Data Manager');
    expect($r->status)->toBe(DeliveryResult::FAILED)->and($r->message)->toContain('Vuelve a conectar Google');
});

it('un token que no se pudo pedir se reintenta si fue pasajero; no si hay que volver a conectar', function () {
    expect(ErrorTranslator::tokenFailure(new ConnectionError('Google no respondió.', 'provider'), 'google:oauth')->status)->toBe(DeliveryResult::RETRY)
        ->and(ErrorTranslator::tokenFailure(ConnectionError::reconnect('Google'), 'google:oauth')->status)->toBe(DeliveryResult::FAILED)
        ->and(ErrorTranslator::tokenFailure(new ConnectionError('Faltan permisos.', 'scopes'), 'google:oauth')->status)->toBe(DeliveryResult::FAILED)
        ->and(ErrorTranslator::tokenFailure(new RuntimeException('Falta autorizar la cuenta.'), 'google:oauth')->status)->toBe(DeliveryResult::FAILED);
});

it('normaliza el correo como lo pide Google: un Gmail sin puntos y, en Data Manager, sin lo que va desde el «+»', function () {
    expect(UserDataHasher::googleEmail(' Ana.Maria+tienda@Gmail.com '))->toBe('anamaria@gmail.com')
        ->and(UserDataHasher::googleEmail('ana.maria+tienda@googlemail.com', false))->toBe('anamaria+tienda@googlemail.com')
        ->and(UserDataHasher::googleEmail('ana.maria+tienda@tienda.co'))->toBe('ana.maria+tienda@tienda.co')
        ->and(UserDataHasher::googleEmail('no-es-correo'))->toBeNull()
        ->and(UserDataHasher::ga4Place(' San José del Guaviare 2 '))->toBe('san josé del guaviare');
});

it('Data Manager: la dirección solo va con el código postal, sin datos no se envía y la prueba lleva un correo de ejemplo', function () {
    $destination = $this->destination($this->ws, Platform::Google);
    $target = app(DataManagerTarget::class);
    $person = ['email' => 'Ana.Maria+promo@Gmail.com', 'firstName' => 'Ana', 'lastName' => 'Pérez', 'country' => 'CO'];

    $ids = $target->build(googleInput($person), $destination)['events'][0]['userData']['userIdentifiers'];
    expect($ids)->toBe([['emailAddress' => hash('sha256', 'anamaria@gmail.com')]]);
    $ids = $target->build(googleInput($person + ['zip' => ' 170001 ']), $destination)['events'][0]['userData']['userIdentifiers'];
    expect($ids[1]['address'])->toBe(['givenName' => hash('sha256', 'ana'), 'familyName' => hash('sha256', 'perez'), 'regionCode' => 'CO', 'postalCode' => '170001']);

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.x', 'expires_in' => 3600]),
        'datamanager.googleapis.com/*' => Http::response(['requestId' => 'r1', 'fieldWarnings' => [['field' => 'events[0].user_data', 'description' => 'ignored', 'reason' => 'x']]]),
    ]);
    Log::spy();

    // Sin correo, teléfono ni clic, Google lo rechazaría (NO_IDENTIFIERS_PROVIDED): ni se llama.
    $empty = $target->send($destination, $target->build(googleInput(), $destination));
    expect($empty->status)->toBe(DeliveryResult::FAILED)->and($empty->errorCode)->toBe('google:NO_IDENTIFIERS_PROVIDED');
    Http::assertNothingSent();

    expect($target->test($destination)->isDelivered())->toBeTrue();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'datamanager.googleapis.com') && $r['validateOnly'] === true
        && $r['events'][0]['userData']['userIdentifiers'] === [['emailAddress' => hash('sha256', 'prueba@imagina.cloud')]]);
    // Lo que Google aceptó con avisos queda en el log, solo con el nombre del campo.
    Log::shouldHaveReceived('warning')->withArgs(fn (mixed $message = null, mixed $context = []) => $message === 'igr.measurement.google_field_warnings' && ($context['fields'] ?? null) === ['events[0].user_data']);
});

it('Data Manager: si Google no responde al renovar el acceso se reintenta; un acceso revocado pide volver a autorizar', function () {
    $destination = $this->destination($this->ws, Platform::Google);
    $target = app(DataManagerTarget::class);
    $payload = $target->build(googleInput(['email' => 'ana@ejemplo.com']), $destination);
    Http::fake([
        'oauth2.googleapis.com/*' => Http::sequence()
            ->push(['error' => 'internal_failure'], 500)
            ->push(['error' => 'rate_limit_exceeded'], 429)
            ->push(['error' => 'invalid_grant'], 400),
    ]);

    expect($target->send($destination, $payload)->status)->toBe(DeliveryResult::RETRY)
        ->and($target->send($destination, $payload)->status)->toBe(DeliveryResult::RETRY);
    $revoked = $target->send($destination, $payload);
    expect($revoked->status)->toBe(DeliveryResult::FAILED)->and($revoked->message)->toContain('invalid_grant')
        ->and($revoked->message)->toContain('Conecta Google en Conexiones')->and($revoked->message)->toContain('Anuncios y conversiones → Plataformas');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'datamanager.googleapis.com'));
});

it('GA4: solo manda un session_id de cifras, la ciudad con sus espacios y no manda eventos de más de 72 horas', function () {
    $destination = $this->destination($this->ws, Platform::Google);
    $target = app(Ga4Target::class);

    expect($target->build(googleInput(['sessionId' => 's_1']), $destination)['events'][0]['params'])->not->toHaveKey('session_id')
        ->and($target->build(googleInput(['sessionId' => '1731880000']), $destination)['events'][0]['params']['session_id'])->toBe('1731880000')
        ->and($target->build(googleInput(['city' => 'Santa Rosa de Cabal', 'email' => 'ana.maria+x@gmail.com']), $destination)['user_data'])->toMatchArray([
            'sha256_email_address' => [hash('sha256', 'anamaria+x@gmail.com')],
            'address' => [['city' => 'santa rosa de cabal']],
        ]);

    Http::fake(['www.google-analytics.com/*' => Http::response(null, 204)]);
    $old = $target->send($destination, $target->build(googleInput(['occurredAt' => now()->subHours(73)->getTimestamp()]), $destination));
    expect($old->status)->toBe(DeliveryResult::FAILED)->and($old->errorCode)->toBe('google:ga4_too_old')->and($old->message)->toContain('72 horas');
    Http::assertNothingSent();
    expect($target->send($destination, $target->build(googleInput(['occurredAt' => now()->subHours(71)->getTimestamp()]), $destination))->isDelivered())->toBeTrue();
});

it('GA4: la prueba con un secreto pegado a mano dice que Google no lo revisa', function () {
    $destination = $this->destination($this->ws, Platform::Google);
    Http::fake(['www.google-analytics.com/debug/mp/collect*' => Http::response(['validationMessages' => []])]);

    $result = app(Ga4Target::class)->test($destination);
    expect($result->isDelivered())->toBeTrue()->and($result->message)->toContain('Tiempo real');

    $res = $this->actingAs($this->owner)->postJson('/api/w/'.$this->ws->publicId().'/measurement/destinations/'.$destination->publicId().'/test')->assertOk();
    expect(collect($res->json('results'))->firstWhere('target', 'ga4')['message'])->toContain('Tiempo real');
});
