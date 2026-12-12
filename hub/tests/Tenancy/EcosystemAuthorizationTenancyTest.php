<?php

use App\Domain\Api\Models\ApiClient;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/../Feature/Api/ApiHelpers.php';

/*
 * Conectar productos de Imagina e Imagina Whats sin copiar claves (0.34.0, A14): el código, el token y la autorización
 * quedan en el negocio que eligió la persona; nadie aprueba, ve ni desconecta en un negocio ajeno.
 */
beforeEach(function () {
    apiEntitlements(perMinute: 300);
    config(['igr.api.ecosystem.redirect_hosts' => ['imagina.test']]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $this->workspaceFor($owner, "Tienda {$k}")];
    }
    $this->verifier = Str::random(64);
    $this->params = [
        'redirect_uri' => 'https://crm.imagina.test/vuelta', 'state' => 's1',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        'webhook_url' => 'https://crm.imagina.test/hooks',
    ];
});

it('el token del código aprobado en un negocio solo ve ese negocio', function () {
    $url = (string) $this->actingAs($this->a->owner)->postJson("/api/w/{$this->a->ws->publicId()}/integrations/ecosystem/crm/authorize", $this->params)->assertOk()->json('redirect_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = (string) $this->postJson('/oauth/ecosystem/token', ['grant_type' => 'authorization_code', 'client_id' => 'crm', 'code' => $query['code'],
        'redirect_uri' => 'https://crm.imagina.test/vuelta', 'code_verifier' => $this->verifier])->assertOk()->json('access_token');

    $this->getJson('/api/v1/me', apiHeaders($token))->assertOk()->assertJsonPath('workspace.id', $this->a->ws->publicId());
    expect(app(CurrentWorkspace::class)->run($this->b->ws, fn () => ApiClient::query()->count() + WebhookSubscription::query()->count()))->toBe(0);
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/integrations")->assertOk()->assertJsonPath('ecosystem.0.connected', false);
});

it('nadie aprueba ni desconecta un producto en un negocio ajeno', function () {
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->a->ws->publicId()}/integrations/ecosystem/crm/authorize", $this->params)->assertNotFound();
    [, $clientA] = apiToken($this->a->ws, ['contacts:read']);
    app(CurrentWorkspace::class)->run($this->a->ws, fn () => $clientA->forceFill(['preset' => 'crm'])->save());

    $this->actingAs($this->b->owner)->deleteJson("/api/w/{$this->b->ws->publicId()}/integrations/ecosystem/crm")->assertOk()->assertJsonPath('revoked', 0);
    $this->actingAs($this->b->owner)->deleteJson("/api/w/{$this->a->ws->publicId()}/integrations/ecosystem/crm")->assertNotFound();
    expect($clientA->refresh()->revoked_at)->toBeNull();
});

it('la autorización de Imagina Whats de un negocio no sirve en otro, ni con la misma persona', function () {
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr-messaging.imagina_whats.oauth.client_id' => 'growth-hub']);
    Http::fake(['whats.test/*' => fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/oauth/token'
        ? Http::response(['access_token' => 'iw-clave-de-a-1234'])
        : Http::response(['data' => ['workspace' => ['name' => 'X'], 'token' => ['abilities' => ['*']]]])]);
    $wsA2 = $this->workspaceFor($this->a->owner, 'Otra de a');

    $url = (string) $this->actingAs($this->a->owner)->postJson("/api/w/{$this->a->ws->publicId()}/channels/whatsapp/imagina-whats/authorize")->assertOk()->json('url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->get('/oauth/imagina-whats/callback?'.http_build_query(['state' => $query['state'], 'code' => 'c']))->assertRedirect();

    $this->actingAs($this->a->owner)->postJson("/api/w/{$wsA2->publicId()}/channels/whatsapp/imagina-whats/check", ['authorized' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('authorized');
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->b->ws->publicId()}/channels/whatsapp/imagina-whats/check", ['authorized' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('authorized');
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->a->ws->publicId()}/channels/whatsapp/imagina-whats/check", ['authorized' => true])->assertNotFound();
});
