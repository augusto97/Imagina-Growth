<?php

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Measurement\Conversions\Platforms\DataManagerTarget;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Connections\Support\ConnectionFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Cambiar o quitar una cuenta de anuncios (0.80.0): la cuenta, su administradora y sus acciones van juntas, «No usar» la
 * quita sin tocar lo demás, y «Qué se envía» solo muestra lo que de verdad sale.
 */

uses(ConnectionFixtures::class, MeasurementFixtures::class);

beforeEach(fn () => $this->setUpConnections());

function caaIn(object $test, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function caaConnection(object $test, string $provider): OAuthConnection
{
    return caaIn($test, fn () => OAuthConnection::query()->create([
        'workspace_id' => $test->ws->id, 'provider' => $provider, 'subject' => '', 'status' => 'active', 'account_name' => 'Ana', 'scopes' => [],
        'credentials' => ['access_token' => 'token-acceso', 'refresh_token' => 'token-refresco'], 'expires_at' => now()->addHour(),
        'assets' => $provider === 'linkedin' ? ['linkedin' => ['ad_accounts' => [['id' => '507', 'urn' => 'urn:li:sponsoredAccount:507', 'name' => 'A'], ['id' => '508', 'urn' => 'urn:li:sponsoredAccount:508', 'name' => 'B']],
            'pages' => [['id' => '24', 'urn' => 'urn:li:organization:24', 'name' => 'P']], 'ad_account' => 'urn:li:sponsoredAccount:507', 'page' => 'urn:li:organization:24']] : [],
    ]));
}

/** @param array<string, string> $config */
function caaDestination(object $test, Platform $platform, array $config, ?OAuthConnection $connection = null): AdDestination
{
    return caaIn($test, fn () => AdDestination::query()->create(['workspace_id' => $test->ws->id, 'platform' => $platform, 'name' => $platform->label(), 'config' => $config,
        'mode' => DestinationMode::Full, 'status' => 'active', 'oauth_connection_id' => $connection?->id]));
}

/** @return array<string, mixed> lo guardado, sin lo vacío */
function caaConfig(object $test, AdDestination $d): array
{
    return array_filter((array) caaIn($test, fn () => $d->fresh()?->config), fn ($v) => $v !== null && $v !== '');
}

const CAA_GOOGLE = ['ads_customer_id' => '1234567890', 'ads_login_customer_id' => '999', 'conversion_action_purchase' => '55', 'conversion_action_lead_won' => '66', 'measurement_id' => 'G-TIENDA1', 'api_secret' => 'mp-secreto'];

it('otra cuenta de Google Ads reemplaza juntas la cuenta, la administradora y las acciones, y olvida los errores de la anterior', function () {
    Http::fake();
    $c = caaConnection($this, 'google');
    $d = caaDestination($this, Platform::Google, CAA_GOOGLE, $c);
    caaIn($this, fn () => $d->recordDelivery('google_data_manager', 'Rechazado por Google: algo', true));
    expect(caaIn($this, fn () => $d->fresh()->last_error))->toContain('Rechazado');

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$c->publicId()}/measurement", ['ads_customer_id' => '5550001111', 'conversion_action_purchase' => '77'])->assertOk();
    expect(caaConfig($this, $d))->toEqual(['ads_customer_id' => '5550001111', 'conversion_action_purchase' => '77', 'measurement_id' => 'G-TIENDA1', 'api_secret' => 'mp-secreto'])
        ->and($res->json('destination.last_error'))->toBeNull()
        ->and(caaIn($this, fn () => $d->fresh()->last_error))->toBeNull();
    Http::assertNothingSent();
});

it('«No usar» quita Google Ads y deja Analytics, y al revés; sin ninguna de las dos no se guarda', function () {
    Http::fake();
    $c = caaConnection($this, 'google');
    $d = caaDestination($this, Platform::Google, CAA_GOOGLE, $c);
    $url = "{$this->api}/connections/{$c->publicId()}/measurement";
    $this->actingAs($this->owner)->postJson($url, ['ads_customer_id' => null])->assertOk();
    expect(caaConfig($this, $d))->toBe(['measurement_id' => 'G-TIENDA1', 'api_secret' => 'mp-secreto'])
        ->and(caaIn($this, fn () => app(DataManagerTarget::class)->supports($d->fresh(), 'order.paid')))->toBeFalse();
    $this->actingAs($this->owner)->postJson($url, ['ga4_stream' => null])->assertUnprocessable()->assertJsonPath('reason', 'asset');
    expect(caaConfig($this, $d))->toHaveKey('api_secret');

    $this->actingAs($this->owner)->postJson($url, ['ads_customer_id' => '1234567890', 'conversion_action_purchase' => '55', 'ga4_stream' => null])->assertOk();
    expect(caaConfig($this, $d))->toBe(['ads_customer_id' => '1234567890', 'conversion_action_purchase' => '55']);
});

it('guardar sin cambiar el sitio de Analytics reutiliza su clave; con otro sitio crea la suya', function () {
    $c = caaConnection($this, 'google');
    $d = caaDestination($this, Platform::Google, CAA_GOOGLE, $c);
    Http::fake([
        'analyticsadmin.googleapis.com/v1beta/properties/321/dataStreams/9' => Http::response(['type' => 'WEB_DATA_STREAM', 'webStreamData' => ['measurementId' => 'G-TIENDA1']]),
        'analyticsadmin.googleapis.com/v1beta/properties/321/dataStreams/8' => Http::response(['type' => 'WEB_DATA_STREAM', 'webStreamData' => ['measurementId' => 'G-OTRO']]),
        'analyticsadmin.googleapis.com/v1beta/properties/321/dataStreams/8/measurementProtocolSecrets' => Http::response(['secretValue' => 'mp-nuevo']),
    ]);
    $url = "{$this->api}/connections/{$c->publicId()}/measurement";
    $this->actingAs($this->owner)->postJson($url, ['ga4_stream' => 'properties/321/dataStreams/9'])->assertOk();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'measurementProtocolSecrets'));
    expect(caaConfig($this, $d))->toMatchArray(['measurement_id' => 'G-TIENDA1', 'api_secret' => 'mp-secreto', 'ads_customer_id' => '1234567890']);

    $this->actingAs($this->owner)->postJson($url, ['ga4_stream' => 'properties/321/dataStreams/8'])->assertOk();
    expect(caaConfig($this, $d))->toMatchArray(['measurement_id' => 'G-OTRO', 'api_secret' => 'mp-nuevo']);
});

it('a mano: se quita un dato público, no un secreto suelto, y otro ID de medición pide su secreto', function () {
    $d = caaDestination($this, Platform::Google, CAA_GOOGLE);
    $url = "{$this->api}/measurement/destinations/{$d->publicId()}";
    $this->actingAs($this->owner)->patchJson($url, ['clear' => ['conversion_action_lead_won']])->assertOk()->assertJsonPath('credentials.conversion_action_lead_won', null);
    expect(caaConfig($this, $d))->toHaveKeys(['ads_customer_id', 'conversion_action_purchase'])->not->toHaveKey('conversion_action_lead_won');
    $this->actingAs($this->owner)->patchJson($url, ['clear' => ['api_secret']])->assertUnprocessable();
    $this->actingAs($this->owner)->patchJson($url, ['credentials' => ['measurement_id' => 'G-NUEVO1']])->assertUnprocessable()->assertJsonValidationErrors('credentials.api_secret');
    expect(caaConfig($this, $d))->toMatchArray(['measurement_id' => 'G-TIENDA1', 'api_secret' => 'mp-secreto']);
    $this->actingAs($this->owner)->patchJson($url, ['clear' => ['ads_customer_id']])->assertOk();
    expect(caaConfig($this, $d))->toBe(['measurement_id' => 'G-TIENDA1', 'api_secret' => 'mp-secreto']);
});

it('LinkedIn: otra cuenta suelta las reglas de la anterior y «No usar» la quita de la conexión y de las conversiones', function () {
    Http::fake();
    $c = caaConnection($this, 'linkedin');
    $d = caaDestination($this, Platform::LinkedIn, ['ad_account_id' => '507', 'conversion_rule_purchase' => '104', 'conversion_rule_lead_qualified' => '105'], $c);
    $url = "{$this->api}/connections/{$c->publicId()}";
    $this->actingAs($this->owner)->postJson("{$url}/measurement", ['ad_account_id' => '507'])->assertOk();
    expect(caaConfig($this, $d))->toHaveKeys(['conversion_rule_purchase', 'conversion_rule_lead_qualified']);
    $this->actingAs($this->owner)->postJson("{$url}/measurement", ['ad_account_id' => '508'])->assertOk();
    expect(caaConfig($this, $d))->toBe(['ad_account_id' => '508']);

    // Sin mandar la página, esa se queda.
    $this->actingAs($this->owner)->postJson("{$url}/linkedin", ['ad_account' => null])->assertOk();
    $this->actingAs($this->owner)->postJson("{$url}/measurement", ['ad_account_id' => null])->assertOk();
    $asset = OAuthConnection::withoutWorkspaceScope()->findOrFail($c->id)->asset('linkedin');
    expect(caaConfig($this, $d))->toBe([])->and($asset['ad_account'])->toBeNull()->and($asset['page'])->toBe('urn:li:organization:24');
});

it('«Qué se envía» muestra solo lo que ese destino admite y a qué le falta su acción', function () {
    $list = fn () => collect($this->actingAs($this->owner)->getJson("{$this->api}/measurement/destinations")->assertOk()->json('destinations'))->keyBy('platform');
    $d = caaDestination($this, Platform::Google, ['ads_customer_id' => '1234567890', 'conversion_action_purchase' => '55', 'conversion_action_lead_qualified' => '66', 'oauth_client_id' => 'c', 'oauth_client_secret' => 's', 'oauth_refresh_token' => 'r']);
    caaIn($this, fn () => $d->forceFill(['events_enabled' => ['page.viewed', 'cart.item_added', 'order.paid', 'form.submitted', 'lead.won', 'lead.qualified']])->save());
    $google = $list()['google'];
    // Solo Google Ads: las páginas y el carrito son de Analytics, que no está.
    expect($google['events_sent'])->toEqualCanonicalizing(['order.paid', 'lead.qualified'])
        ->and($google['events_missing'])->toContain('form.submitted', 'lead.won')->not->toContain('page.viewed', 'order.paid', 'lead.qualified')
        ->and($google['events_enabled'])->toContain('page.viewed');

    $c = caaConnection($this, 'linkedin');
    caaDestination($this, Platform::LinkedIn, ['ad_account_id' => '507', 'conversion_rule_purchase' => '104'], $c);
    $linkedin = $list()['linkedin'];
    expect($linkedin['events_sent'])->toBe(['order.paid'])->and($linkedin['events_missing'])->toContain('form.submitted', 'lead.qualified');

    // Meta no pide acciones: nada que elegir.
    caaDestination($this, Platform::Meta, ['dataset_id' => '123456789012345', 'access_token' => 'EAAB']);
    expect($list()['meta']['events_missing'])->toBe([])->and($list()['meta']['events_sent'])->toContain('order.paid', 'lead.qualified');
});
