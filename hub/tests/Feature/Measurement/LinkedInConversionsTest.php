<?php

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\ConversionInputFactory;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\Platforms\LinkedInTarget;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Listeners\ConversionRouter;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Connections\Support\ConnectionFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Conversions API de LinkedIn (0.66.0): el destino sale de la conexión, cada evento va a la regla de conversión que se
 * eligió o se creó desde Medición, el payload lleva el correo y el teléfono con SHA-256, el clic del anuncio
 * (li_fat_id), el valor y el eventId para no contar dos veces, y los errores de LinkedIn se dicen en palabras.
 * Todo con Http::fake.
 */

uses(ConnectionFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    $this->setUpConnections();
    config(['igr-connections.linkedin.api_url' => 'https://api.linkedin.test/rest']);
    [$this->site] = $this->connectedSite($this->ws);
});

function liConvIn(object $test, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function liConvConnection(object $test, string $status = 'active'): OAuthConnection
{
    return liConvIn($test, fn () => OAuthConnection::query()->create([
        'workspace_id' => $test->ws->id, 'provider' => 'linkedin', 'subject' => '', 'status' => $status, 'account_name' => 'Clínica Sonrisa Ads',
        'scopes' => ['r_ads', 'r_organization_admin', 'rw_conversions'], 'credentials' => ['access_token' => 'AQV-acceso-linkedin', 'refresh_token' => 'AQX-refresh'],
        'expires_at' => now()->addDays(50),
        'assets' => ['linkedin' => [
            'ad_accounts' => [['id' => '507404993', 'urn' => 'urn:li:sponsoredAccount:507404993', 'name' => 'Clínica Sonrisa Ads', 'currency' => 'COP', 'status' => 'ACTIVE', 'test' => false]],
            'pages' => [], 'ad_account' => 'urn:li:sponsoredAccount:507404993', 'page' => null,
        ]],
    ]));
}

function liConvDestination(object $test, ?OAuthConnection $connection = null, array $config = []): AdDestination
{
    $connection ??= liConvConnection($test);

    return liConvIn($test, fn () => AdDestination::query()->create([
        'workspace_id' => $test->ws->id, 'platform' => Platform::LinkedIn, 'name' => 'LinkedIn', 'mode' => DestinationMode::ServerOnly, 'status' => 'active',
        'oauth_connection_id' => $connection->id,
        'config' => $config + ['ad_account_id' => '507404993', 'conversion_rule_purchase' => '104012', 'conversion_rule_lead' => '104013'],
    ]));
}

/** Las reglas de la cuenta: una de la Conversions API prendida, una apagada y una del Insight Tag (no sirve). */
function liConvRules(): array
{
    return ['elements' => [
        ['id' => 104012, 'name' => 'Compra web', 'type' => 'PURCHASE', 'conversionMethod' => 'CONVERSIONS_API', 'enabled' => true],
        ['id' => 104013, 'name' => 'Lead web', 'type' => 'LEAD', 'conversionMethod' => 'CONVERSIONS_API', 'enabled' => false],
        ['id' => 99, 'name' => 'Visita (Insight Tag)', 'type' => 'VIEW_CONTENT', 'conversionMethod' => 'INSIGHT_TAG', 'enabled' => true],
    ]];
}

/** La conversión de un order.paid (con el clic de LinkedIn) ya extraída del sobre. */
function liConvInput(object $test, EventIngested $event): ConversionInput
{
    return liConvIn($test, fn () => app(ConversionInputFactory::class)->make($event, $test->ws, $test->site));
}

it('elige la cuenta desde la conexión, lista y crea la regla de cada evento, y la prueba revisa que sigan prendidas', function () {
    $connection = liConvConnection($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/measurement", ['ad_account_id' => '111'])
        ->assertUnprocessable()->assertJsonPath('reason', 'asset');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/measurement", ['ad_account_id' => '507404993', 'conversion_rule_purchase' => 'urn:lla:llaPartnerConversion:104012'])->assertOk();
    expect($res->json('destination'))->toMatchArray(['platform' => 'linkedin', 'status' => 'active'])
        ->and($res->json('destination.connection.provider'))->toBe('linkedin')
        ->and(collect($res->json('destination.linkedin.slots'))->firstWhere('key', 'purchase'))->toMatchArray(['type' => 'PURCHASE', 'rule' => '104012', 'events' => ['order.paid']]);
    $destination = liConvIn($this, fn () => AdDestination::query()->where('platform', 'linkedin')->sole());
    expect($destination->credential('ad_account_id'))->toBe('507404993')->and($destination->credential('conversion_rule_purchase'))->toBe('104012')
        ->and($destination->config)->not->toHaveKey('access_token');   // el token vive solo en la conexión

    // Las reglas de la Conversions API de la cuenta (las del Insight Tag no sirven para enviar desde el servidor).
    Http::fake([
        'api.linkedin.test/rest/conversions?q=account*' => Http::response(liConvRules()),
        'api.linkedin.test/rest/conversions?autoAssociationType=ALL_CAMPAIGNS' => Http::response([], 201, ['x-restli-id' => '104099']),
    ]);
    $rules = $this->actingAs($this->owner)->getJson("{$this->api}/measurement/destinations/{$destination->publicId()}/linkedin-rules")->assertOk();
    expect(collect($rules->json('data'))->pluck('id')->all())->toBe(['104012', '104013'])
        ->and($rules->json('data.1'))->toMatchArray(['urn' => 'urn:lla:llaPartnerConversion:104013', 'type' => 'LEAD', 'enabled' => false]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'conversions?q=account&account=urn%3Ali%3AsponsoredAccount%3A507404993')
        && $r->hasHeader('LinkedIn-Version', '202611') && $r->hasHeader('Authorization', 'Bearer AQV-acceso-linkedin'));

    // Crear la regla del lead desde aquí: Conversions API, asociada a las campañas, y queda elegida.
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->postJson("{$this->api}/measurement/destinations/{$destination->publicId()}/linkedin-rules", ['slot' => 'lead'])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/measurement/destinations/{$destination->publicId()}/linkedin-rules", ['slot' => 'pago'])->assertUnprocessable();
    $created = $this->actingAs($this->owner)->postJson("{$this->api}/measurement/destinations/{$destination->publicId()}/linkedin-rules", ['slot' => 'lead'])->assertCreated();
    expect($created->json('rule'))->toMatchArray(['id' => '104099', 'urn' => 'urn:lla:llaPartnerConversion:104099', 'type' => 'LEAD'])
        ->and(collect($created->json('destination.linkedin.slots'))->firstWhere('key', 'lead')['rule'])->toBe('104099');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), 'conversions?autoAssociationType=ALL_CAMPAIGNS')
        && $r['account'] === 'urn:li:sponsoredAccount:507404993' && $r['conversionMethod'] === 'CONVERSIONS_API' && $r['type'] === 'LEAD'
        && $r['name'] === 'Imagina Growth · Lead');
    expect(DB::table('audit_logs')->where('action', 'measurement.linkedin_rule_created')->count())->toBe(1);

    // La prueba: la regla de compra existe y está prendida; la del lead recién creada todavía no aparece → se dice cuál.
    $destination = liConvIn($this, fn () => $destination->fresh());
    $test = app(LinkedInTarget::class)->test($destination);
    expect($test->status)->toBe(DeliveryResult::FAILED)->and($test->message)->toContain('104099');
    $this->refake(['api.linkedin.test/rest/conversions*' => Http::response(liConvRules())]);
    $destination->config = array_replace($destination->config ?? [], ['conversion_rule_lead' => null]);
    expect(app(LinkedInTarget::class)->test($destination)->status)->toBe(DeliveryResult::DELIVERED);
    $destination->config = array_replace($destination->config ?? [], ['conversion_rule_lead' => '104013']);
    expect(app(LinkedInTarget::class)->test($destination)->message)->toContain('no existe o está apagada');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'conversionEvents'));
});

it('arma la compra con el correo y el teléfono con SHA-256, el clic de LinkedIn, el valor y el eventId del evento', function () {
    $destination = liConvDestination($this);
    $input = liConvInput($this, $this->paidEvent($this->ws, $this->site->id, ['click_ids' => ['li_fat_id' => 'f1e2d3c4-b5a6-4789-9abc-def012345678']]));
    $target = app(LinkedInTarget::class);
    expect($target->supports($destination, 'order.paid'))->toBeTrue()
        ->and($target->supports($destination, 'form.submitted'))->toBeTrue()
        ->and($target->supports($destination, 'cart.item_added'))->toBeFalse();   // sin regla elegida, ese evento no se envía

    $payload = $target->build($input, $destination);
    expect($payload['conversion'])->toBe('urn:lla:llaPartnerConversion:104012')
        ->and($payload['eventId'])->toBe('0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7a')
        ->and($payload['conversionHappenedAt'])->toBe(strtotime('2026-11-17T18:05:00-05:00') * 1000)
        ->and($payload['conversionValue'])->toBe(['currencyCode' => 'COP', 'amount' => '282000.00'])
        ->and($payload['user']['userIds'])->toContain(
            ['idType' => 'SHA256_EMAIL', 'idValue' => hash('sha256', 'ana@ejemplo.com')],
            ['idType' => 'LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID', 'idValue' => 'f1e2d3c4-b5a6-4789-9abc-def012345678'],
            ['idType' => 'PLAINTEXT_IP_ADDRESS', 'idValue' => '190.24.1.10'],
        )
        ->and(json_encode($payload))->not->toContain('ana@ejemplo.com')
        ->and($target->matchKeys($payload))->toContain('email', 'click_id', 'ip');

    // El teléfono va con SHA-256 en E.164 sin «+»; el nombre, en pareja y con SHA-256.
    $phone = collect($payload['user']['userIds'])->firstWhere('idType', 'SHA256_PHONE');
    expect($phone)->not->toBeNull()->and($phone['idValue'])->toMatch('/^[a-f0-9]{64}$/')->and($phone['idValue'])->not->toBe('573001234567');
    expect($payload['user']['userInfo'])->toMatchArray(['hashedFirstName' => hash('sha256', 'ana'), 'hashedLastName' => hash('sha256', 'ruiz'), 'countryCode' => 'CO'])
        ->and($target->matchKeys($payload))->toContain('phone', 'name');

    // Sin la conexión activa o sin la regla, no se envía.
    $connection = liConvIn($this, fn () => OAuthConnection::query()->findOrFail($destination->oauth_connection_id));
    $connection->forceFill(['status' => 'expired'])->save();
    expect($target->supports(liConvIn($this, fn () => $destination->fresh()), 'order.paid'))->toBeFalse();
});

it('deduplica: el mismo evento sale una sola vez hacia LinkedIn, en su cola y con el eventId del evento', function () {
    Queue::fake();
    liConvDestination($this);
    $router = app(ConversionRouter::class);
    $event = $this->paidEvent($this->ws, $this->site->id, ['click_ids' => ['li_fat_id' => 'f1e2d3c4']]);
    $router->handle($event);
    $router->handle($event);
    Queue::assertPushedOn('conversions:linkedin', DeliverConversion::class, fn (DeliverConversion $j) => $j->target === 'linkedin_capi'
        && $j->payload['eventId'] === $event->eventId && $j->payload['conversion'] === 'urn:lla:llaPartnerConversion:104012');
    Queue::assertPushed(DeliverConversion::class, 1);
});

it('envía a conversionEvents con el token de la conexión y traduce los errores de LinkedIn a palabras', function () {
    $destination = liConvDestination($this);
    $target = app(LinkedInTarget::class);
    $payload = $target->build(liConvInput($this, $this->paidEvent($this->ws, $this->site->id, ['click_ids' => ['li_fat_id' => 'f1e2d3c4-b5a6-4789-9abc-def012345678']])), $destination);

    Http::fake(['api.linkedin.test/rest/conversionEvents' => Http::response(null, 201)]);
    $ok = $target->send($destination, $payload);
    expect($ok->status)->toBe(DeliveryResult::DELIVERED);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'rest/conversionEvents') && $r->hasHeader('Authorization', 'Bearer AQV-acceso-linkedin')
        && $r->hasHeader('LinkedIn-Version', '202611') && $r->hasHeader('X-Restli-Protocol-Version', '2.0.0') && $r['eventId'] === $payload['eventId']);

    $cases = [
        [Http::response(['status' => 400, 'message' => 'INVALID_CONVERSION_TIME: conversionHappenedAt is older than 90 days'], 400), DeliveryResult::FAILED, 'linkedin:old_event', 'últimos 90 días'],
        [Http::response(['status' => 400, 'message' => 'Conversion urn:lla:llaPartnerConversion:104012 is deleted'], 400), DeliveryResult::FAILED, 'linkedin:rule_deleted', 'Elige o crea otra en Medición'],
        [Http::response(['status' => 403, 'message' => 'Not enough permissions to access: conversionEvents'], 403), DeliveryResult::FAILED, 'linkedin:403', 'Conversions API'],
        [Http::response(['message' => 'Too many requests'], 429), DeliveryResult::RETRY, 'linkedin:429', 'limitó'],
        [Http::response(['message' => 'Internal'], 503), DeliveryResult::RETRY, 'linkedin:503', 'error temporal'],
        [Http::response(['status' => 401, 'message' => 'Invalid access token'], 401), DeliveryResult::FAILED, 'linkedin:401', 'Vuelve a conectarla'],
        // Un 401 de rol no pide reconectar (0.69.7).
        [Http::response(['status' => 401, 'message' => "The member doesn't have permission to access this ad account"], 401), DeliveryResult::FAILED, 'linkedin:401', 'necesita un rol'],
        [Http::response(['status' => 426, 'message' => 'Requested version 20250100 is not active'], 426), DeliveryResult::FAILED, 'linkedin:426', 'IGR_LINKEDIN_VERSION'],
    ];
    foreach ($cases as [$response, $status, $code, $text]) {
        $this->refake(['api.linkedin.test/rest/conversionEvents' => $response]);
        $result = $target->send($destination, $payload);
        expect($result->status)->toBe($status)->and($result->errorCode)->toBe($code)->and($result->message)->toContain($text);
    }

    // Sin nada con qué reconocer a la persona no se llama a LinkedIn.
    $this->refake([]);
    $empty = $target->send($destination, ['conversion' => 'urn:lla:llaPartnerConversion:104012', 'user' => ['userIds' => []], 'eventId' => 'x']);
    expect($empty->errorCode)->toBe('linkedin:no_match');
    Http::assertNothingSent();
});

it('userInfo solo va con el nombre y el apellido, normalizados como pide LinkedIn (0.69.7)', function () {
    $destination = liConvDestination($this);
    $input = liConvInput($this, $this->paidEvent($this->ws, $this->site->id));
    $target = app(LinkedInTarget::class);
    $with = fn (array $changes) => new ConversionInput(...array_merge(get_object_vars($input), $changes));

    // Desde la 202609 LinkedIn rechaza el evento si userInfo va sin el par: sin apellido no va nada (ni el país).
    $payload = $target->build($with(['firstName' => 'Ana', 'lastName' => null, 'companyName' => 'Clínica Sonrisa']), $destination);
    expect($payload['user'])->not->toHaveKey('userInfo')->and($target->matchKeys($payload))->not->toContain('name');

    // Minúsculas, sin espacios ni signos y con las tildes en UTF-8.
    $payload = $target->build($with(['firstName' => ' María José ', 'lastName' => "De la Torre-O'Neil"]), $destination);
    expect($payload['user']['userInfo'])->toMatchArray(['hashedFirstName' => hash('sha256', 'maríajosé'), 'hashedLastName' => hash('sha256', 'delatorreoneil')]);
    expect(LinkedInTarget::normalizedName('  Ángela  Pérez. '))->toBe('ángelapérez')
        ->and(LinkedInTarget::normalizedName(null))->toBe('');
});
