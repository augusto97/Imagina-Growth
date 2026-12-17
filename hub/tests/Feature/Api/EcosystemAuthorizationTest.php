<?php

use App\Domain\Api\Models\ApiClient;
use App\Domain\Api\Support\EcosystemAuthorization;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/ApiHelpers.php';

/*
 * Conectar los productos de Imagina sin copiar el token (0.34.0, revisión de módulos A14; docs/api-publica.md §8.1): el
 * producto manda a la persona a autorizar, ella elige el negocio y aprueba, y el producto canjea el código (PKCE S256)
 * por su token y su webhook. Pegar el token («Conectar a mano») sigue funcionando.
 */
beforeEach(function () {
    apiEntitlements(perMinute: 300);
    config(['igr.api.ecosystem.redirect_hosts' => ['imagina.test']]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = fn (string $path) => '/api/w/'.$this->ws->publicId().'/'.ltrim($path, '/');
    $this->verifier = Str::random(64);
    $this->challenge = rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    $this->params = [
        'client_id' => 'crm', 'redirect_uri' => 'https://crm.imagina.test/conectar/vuelta', 'state' => 'estado-del-crm',
        'code_challenge' => $this->challenge, 'code_challenge_method' => 'S256', 'webhook_url' => 'https://crm.imagina.test/hooks/growth',
    ];
});

/** Aprueba como el dueño y devuelve el código que vuelve al producto. */
function ecoApprove($test, array $override = [], $user = null): string
{
    $res = $test->actingAs($user ?? $test->owner)->postJson(($test->api)('integrations/ecosystem/crm/authorize'), $override + $test->params)->assertOk();
    $url = (string) $res->json('redirect_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($url)->toStartWith('https://crm.imagina.test/conectar/vuelta?')->and($query['state'])->toBe('estado-del-crm');

    return (string) $query['code'];
}

function ecoExchange($test, string $code, array $override = [])
{
    return $test->postJson('/oauth/ecosystem/token', $override + [
        'grant_type' => 'authorization_code', 'client_id' => 'crm', 'code' => $code,
        'redirect_uri' => 'https://crm.imagina.test/conectar/vuelta', 'code_verifier' => $test->verifier,
    ]);
}

it('el producto manda a la persona a la pantalla de consentimiento; con un producto o una vuelta que no sirven, nunca redirige afuera', function () {
    $home = rtrim((string) config('app.url'), '/');
    $res = $this->get('/oauth/ecosystem/authorize?'.http_build_query($this->params))->assertRedirect();
    expect($res->headers->get('Location'))->toStartWith($home.'/conectar-producto?client_id=crm&redirect_uri=')
        ->toContain('code_challenge='.$this->challenge)->toContain('state=estado-del-crm');

    $this->get('/oauth/ecosystem/authorize?'.http_build_query(['client_id' => 'inventado'] + $this->params))
        ->assertRedirect($home.'/conectar-producto?error=invalid_client');
    foreach (['https://malo.test/vuelta', 'http://crm.imagina.test/vuelta', 'https://imagina.test.malo.test/x', 'https://crm.imagina.test/x#f'] as $bad) {
        $this->get('/oauth/ecosystem/authorize?'.http_build_query(['redirect_uri' => $bad] + $this->params))
            ->assertRedirect($home.'/conectar-producto?error=invalid_redirect_uri');
    }
    // Sin PKCE S256 el error vuelve al producto, con su state.
    $this->get('/oauth/ecosystem/authorize?'.http_build_query(['code_challenge_method' => 'plain'] + $this->params))
        ->assertRedirect('https://crm.imagina.test/conectar/vuelta?error=invalid_request&state=estado-del-crm');
});

it('la pantalla de consentimiento dice qué producto, qué permisos y a dónde vuelve; pide la sesión', function () {
    $this->getJson('/api/ecosystem/authorize?'.http_build_query($this->params))->assertUnauthorized();
    $res = $this->actingAs($this->owner)->getJson('/api/ecosystem/authorize?'.http_build_query($this->params))->assertOk();
    expect($res->json('product.key'))->toBe('crm')->and($res->json('product.scopes'))->toContain('leads:write')
        ->and($res->json('redirect_host'))->toBe('crm.imagina.test')->and($res->json('webhook'))->toBeTrue()->and($res->json('webhook_host'))->toBe('crm.imagina.test')
        ->and($res->json('deny_url'))->toBe('https://crm.imagina.test/conectar/vuelta?error=access_denied&state=estado-del-crm');
    $this->actingAs($this->owner)->getJson('/api/ecosystem/authorize?'.http_build_query(['redirect_uri' => 'https://malo.test/x'] + $this->params))
        ->assertUnprocessable()->assertJsonPath('error', 'invalid_redirect_uri');
});

it('la vuelta y el webhook son del producto: no sirve otro subdominio ni un webhook a otro servidor (C6)', function () {
    $home = rtrim((string) config('app.url'), '/');
    // Cualquier subdominio ya no: solo el dominio mismo y el del producto (`crm.`).
    expect(EcosystemAuthorization::allowedRedirect('https://crm.imagina.test/cb', 'crm'))->toBeTrue()
        ->and(EcosystemAuthorization::allowedRedirect('https://imagina.test/cb', 'crm'))->toBeTrue()
        ->and(EcosystemAuthorization::allowedRedirect('https://x.imagina.test/cb', 'crm'))->toBeFalse()
        ->and(EcosystemAuthorization::allowedRedirect('https://base.imagina.test/cb', 'crm'))->toBeFalse()
        ->and(EcosystemAuthorization::allowedRedirect('https://a.crm.imagina.test/cb', 'crm'))->toBeFalse();
    $this->get('/oauth/ecosystem/authorize?'.http_build_query(['redirect_uri' => 'https://sitio-de-prueba.imagina.test/cb'] + $this->params))
        ->assertRedirect($home.'/conectar-producto?error=invalid_redirect_uri');

    // El webhook a otro servidor: el error vuelve al producto y aprobar da 422.
    $this->get('/oauth/ecosystem/authorize?'.http_build_query(['webhook_url' => 'https://atacante.test/hook'] + $this->params))
        ->assertRedirect('https://crm.imagina.test/conectar/vuelta?error=invalid_request&state=estado-del-crm');
    $this->actingAs($this->owner)->postJson(($this->api)('integrations/ecosystem/crm/authorize'), ['webhook_url' => 'https://x.imagina.test/hook'] + $this->params)
        ->assertUnprocessable();
    expect(DB::table('ecosystem_auth_codes')->count())->toBe(0);

    // Con la URL de «Conectar» del producto, su dominio también sirve.
    config(['igr.api.ecosystem.connect_urls' => ['crm' => 'https://app.crm-imagina.test/conectar-growth']]);
    expect(EcosystemAuthorization::allowedRedirect('https://app.crm-imagina.test/vuelta', 'crm'))->toBeTrue()
        ->and(EcosystemAuthorization::allowedRedirect('https://app.crm-imagina.test/vuelta', 'base'))->toBeFalse();

    // Con URL exactas, solo esas (ni otra ruta del mismo dominio), y el webhook en su dominio.
    config(['igr.api.ecosystem.redirect_uris' => ['crm' => 'https://crm.imagina.test/conectar/vuelta, https://crm2.imagina.test/vuelta']]);
    expect(EcosystemAuthorization::allowedRedirect('https://crm.imagina.test/conectar/vuelta', 'crm'))->toBeTrue()
        ->and(EcosystemAuthorization::allowedRedirect('https://crm2.imagina.test/vuelta', 'crm'))->toBeTrue()
        ->and(EcosystemAuthorization::allowedRedirect('https://crm.imagina.test/otra', 'crm'))->toBeFalse()
        ->and(EcosystemAuthorization::allowedWebhook('https://crm2.imagina.test/hooks', 'crm'))->toBeTrue()
        ->and(EcosystemAuthorization::allowedWebhook('https://imagina.test/hooks', 'crm'))->toBeFalse();
    ecoApprove($this);
});

it('aprobar pide administrar la API y el plan con API; deja un código de un solo uso y lo audita', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->postJson(($this->api)('integrations/ecosystem/crm/authorize'), $this->params)->assertForbidden();
    $this->actingAs($this->owner)->postJson(($this->api)('integrations/ecosystem/crm/authorize'), ['redirect_uri' => 'https://malo.test/x'] + $this->params)
        ->assertUnprocessable()->assertJsonValidationErrors('redirect_uri');
    $this->actingAs($this->owner)->postJson(($this->api)('integrations/ecosystem/inventado/authorize'), $this->params)->assertNotFound();

    $code = ecoApprove($this);
    expect(strlen($code))->toBeGreaterThanOrEqual(43)
        ->and(DB::table('ecosystem_auth_codes')->count())->toBe(1)
        ->and(DB::table('ecosystem_auth_codes')->value('id'))->toBe(hash('sha256', $code))
        ->and(json_encode(DB::table('ecosystem_auth_codes')->first()))->not->toContain('crm.imagina.test')
        ->and(DB::table('audit_logs')->where('action', 'integration.ecosystem_authorized')->exists())->toBeTrue();

    apiEntitlements(deny: ['api']);
    $this->actingAs($this->owner)->postJson(($this->api)('integrations/ecosystem/crm/authorize'), $this->params)
        ->assertUnprocessable()->assertJsonValidationErrors('workspace');
});

it('el producto canjea el código con PKCE por su token y su webhook, una sola vez', function () {
    $code = ecoApprove($this);
    $res = ecoExchange($this, $code)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $token = (string) $res->json('access_token');
    expect($token)->toStartWith('igr_')->and($res->json('token_type'))->toBe('Bearer')
        ->and($res->json('scope'))->toContain('leads:write')
        ->and($res->json('workspace.id'))->toBe($this->ws->publicId())
        ->and($res->json('webhook.preset'))->toBe('crm')->and($res->json('webhook.secret'))->toStartWith('whsec_')
        ->and($res->json('webhook_error'))->toBeNull();
    $this->getJson('/api/v1/me', apiHeaders($token))->assertOk();
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $client = ApiClient::query()->sole();
        expect($client->preset)->toBe('crm')->and($client->created_by)->toBe($this->owner->id)
            ->and(WebhookSubscription::query()->sole()->preset)->toBe('crm');
    });
    expect(DB::table('audit_logs')->where('action', 'integration.ecosystem_connected')->value('changes'))->toContain('authorization');

    // Un código usado no vale otra vez.
    ecoExchange($this, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    $this->getJson(($this->api)('integrations'))->assertJsonPath('ecosystem.0.connected', true)->assertJsonPath('ecosystem.0.connections', 1);
});

it('rechaza el verificador equivocado, otra vuelta, otro producto, un código vencido y un tipo de canje distinto', function () {
    $code = ecoApprove($this);
    ecoExchange($this, $code, ['code_verifier' => Str::random(64)])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    // El intento fallido gasta el código.
    ecoExchange($this, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    ecoExchange($this, ecoApprove($this), ['redirect_uri' => 'https://crm.imagina.test/otra'])->assertJsonPath('error', 'invalid_grant');
    ecoExchange($this, ecoApprove($this), ['client_id' => 'reports'])->assertJsonPath('error', 'invalid_grant');
    ecoExchange($this, 'x', ['client_id' => 'inventado'])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    ecoExchange($this, 'x', ['grant_type' => 'client_credentials'])->assertJsonPath('error', 'unsupported_grant_type');
    ecoExchange($this, 'x', ['code_verifier' => null])->assertJsonPath('error', 'invalid_request');

    $late = ecoApprove($this);
    $this->travel(11)->minutes();
    ecoExchange($this, $late)->assertJsonPath('error', 'invalid_grant');
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => ApiClient::query()->count()))->toBe(0);
});

it('no entrega el token si quien aprobó ya no administra la API o el plan dejó de incluirla', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $code = ecoApprove($this, [], $admin);
    $this->ws->users()->updateExistingPivot($admin->id, ['role' => WorkspaceRole::Marketing->value]);
    ecoExchange($this, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    $code = ecoApprove($this);
    apiEntitlements(deny: ['api']);
    ecoExchange($this, $code)->assertJsonPath('error', 'invalid_grant');
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => ApiClient::query()->count()))->toBe(0);
});

it('si el webhook ya no cabe, el token sale igual y dice por qué falta el webhook', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        for ($i = 0; $i < 25; $i++) {
            WebhookSubscription::query()->create(['workspace_id' => $this->ws->id, 'name' => "H{$i}", 'url' => "https://h{$i}.imagina.test/x",
                'events' => ['order.*'], 'secret' => 'whsec_'.Str::random(40), 'status' => WebhookSubscription::ACTIVE, 'consecutive_failures' => 0]);
        }
    });
    $res = ecoExchange($this, ecoApprove($this))->assertOk();
    expect($res->json('access_token'))->toStartWith('igr_')->and($res->json('webhook'))->toBeNull()
        ->and($res->json('webhook_error'))->toContain('25');
});

it('«Desconectar» revoca los tokens del producto y borra sus webhooks; conectar a mano sigue igual', function () {
    $token = (string) ecoExchange($this, ecoApprove($this))->json('access_token');
    $manual = $this->actingAs($this->owner)->postJson(($this->api)('integrations/ecosystem/crm'), ['webhook_url' => 'https://crm.imagina.test/hooks/otro'])->assertCreated();
    expect($manual->json('token'))->toStartWith('igr_')->and($manual->json('secret'))->toStartWith('whsec_');
    [$other] = apiToken($this->ws, ['contacts:read']);

    $this->actingAs($this->owner)->deleteJson(($this->api)('integrations/ecosystem/crm'))->assertOk()->assertJsonPath('revoked', 2);
    $this->getJson('/api/v1/me', apiHeaders($token))->assertUnauthorized();
    $this->getJson('/api/v1/me', apiHeaders((string) $manual->json('token')))->assertUnauthorized();
    $this->getJson('/api/v1/me', apiHeaders($other))->assertOk();
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => WebhookSubscription::query()->count()))->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'integration.ecosystem_disconnected')->exists())->toBeTrue();
    $this->actingAs($this->owner)->getJson(($this->api)('integrations'))->assertJsonPath('ecosystem.0.connected', false);

    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->deleteJson(($this->api)('integrations/ecosystem/crm'))->assertForbidden();
});

it('«Conectar» en Integraciones lleva a la página del producto solo si es https', function () {
    config(['igr.api.ecosystem.connect_urls' => ['crm' => 'https://crm.imagina.test/conectar-growth', 'base' => 'http://base.imagina.test/x']]);
    $res = $this->actingAs($this->owner)->getJson(($this->api)('integrations'))->assertOk();
    $byKey = collect($res->json('ecosystem'))->keyBy('key');
    expect($byKey['crm']['connect_url'])->toBe('https://crm.imagina.test/conectar-growth')
        ->and($byKey['base']['connect_url'])->toBeNull()
        ->and($res->json('authorize_url'))->toEndWith('/oauth/ecosystem/authorize')
        ->and($res->json('token_url'))->toEndWith('/oauth/ecosystem/token');
});
