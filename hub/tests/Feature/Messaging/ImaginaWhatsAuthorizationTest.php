<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Conectar Imagina Whats sin copiar la clave (0.34.0, revisión de módulos A14; docs/api-publica.md §8.2): el hub es un
 * cliente público de OAuth 2.1 con PKCE. Imagina Whats todavía no ofrece el flujo: aquí se prueba con un doble
 * (Http::fake) el lado del hub — la URL de autorización, la vuelta con el `state` firmado y el canje del código — y que
 * pegar la clave sigue funcionando.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'America/Bogota'));
    config([
        'igr-messaging.imagina_whats.url' => 'https://whats.test',
        'igr-messaging.imagina_whats.oauth.client_id' => 'growth-hub',
    ]);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->iw = new ArrayObject(['token' => null]);
    $iw = $this->iw;
    Http::fake(['whats.test/*' => function (HttpRequest $r) use ($iw) {
        $path = parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/oauth/token' => $iw['token'] ?? Http::response(['access_token' => 'iw-clave-autorizada-123', 'token_type' => 'Bearer']),
            $path === '/api/v1/me' => Http::response(['data' => ['workspace' => ['name' => 'Clínica en Imagina Whats'], 'credits' => ['balance' => 120],
                'token' => ['abilities' => ['*']]]]),
            $path === '/api/v1/whatsapp/accounts' => Http::response(['data' => [['id' => 7, 'phone' => '+573105550000', 'label' => 'Ventas', 'status' => 'connected', 'is_enabled' => true]],
                'meta' => ['next_cursor' => null]]),
            $path === '/api/v1/webhooks' && $r->method() === 'GET' => Http::response(['data' => []]),
            $path === '/api/v1/webhooks' && $r->method() === 'POST' => Http::response(['data' => ['id' => 31, 'secret' => 'sec-nuevo']], 201),
            str_starts_with($path, '/api/v1/webhooks/31') => Http::response(['data' => ['id' => 31]]),
            default => Http::response(['error' => ['code' => 'not_found']], 404),
        };
    }]);
});

/** Empieza la autorización como `$user` y devuelve [state, query de la URL de Imagina Whats]. */
function iwAuthorize($test, $user = null): array
{
    $url = (string) $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/channels/whatsapp/imagina-whats/authorize")->assertOk()->json('url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($url)->toStartWith('https://whats.test/oauth/authorize?');

    return [(string) $query['state'], $query];
}

function iwBack($test, array $query): string
{
    return (string) $test->get('/oauth/imagina-whats/callback?'.http_build_query($query))->assertRedirect()->headers->get('Location');
}

it('sin el client_id configurado solo se ofrece pegar la clave', function () {
    config(['igr-messaging.imagina_whats.oauth.client_id' => null]);
    $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->assertJsonPath('meta.imagina_whats.oauth', false);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/authorize")->assertUnprocessable();
});

it('la URL de autorización lleva el cliente, la vuelta, los permisos, el state firmado y el desafío S256', function () {
    $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertJsonPath('meta.imagina_whats.oauth', true);
    [$state, $query] = iwAuthorize($this);
    expect($query)->toMatchArray(['response_type' => 'code', 'client_id' => 'growth-hub', 'code_challenge_method' => 'S256',
        'redirect_uri' => rtrim((string) config('app.url'), '/').'/oauth/imagina-whats/callback'])
        ->and(explode(' ', $query['scope']))->toContain('wa.send', 'webhooks.manage', 'contacts.view')
        ->and(strlen($query['code_challenge']))->toBe(43)
        ->and(DB::table('oauth_states')->where('provider', 'imagina_whats')->count())->toBe(1);

    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->postJson("{$this->api}/channels/whatsapp/imagina-whats/authorize")->assertForbidden();
});

it('canjea el código con el verificador y vuelve a Conexiones sin la clave; después se elige el número y se conecta', function () {
    [$state] = iwAuthorize($this);
    $location = iwBack($this, ['state' => $state, 'code' => 'codigo-de-whats']);
    expect($location)->toEndWith("/w/{$this->ws->publicId()}/conexiones?conexion=imagina_whats&estado=ok")
        ->not->toContain('iw-clave-autorizada-123');
    $exchange = Http::recorded(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/oauth/token')->first()[0];
    expect($exchange['grant_type'])->toBe('authorization_code')->and($exchange['code'])->toBe('codigo-de-whats')
        ->and($exchange['client_id'])->toBe('growth-hub')->and(strlen($exchange['code_verifier']))->toBeGreaterThanOrEqual(43);

    // El state es de un solo uso.
    expect(iwBack($this, ['state' => $state, 'code' => 'otro']))->toContain('conexion=invalida');

    $check = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['authorized' => true])->assertOk();
    expect($check->json('data.numbers.0.id'))->toBe(7)
        ->and(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/v1/me'))->last()[0]->header('Authorization')[0])->toBe('Bearer iw-clave-autorizada-123');

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", ['authorized' => true, 'wa_account_id' => 7, 'accept_risk' => true])->assertCreated();
    expect(json_encode($res->json()))->not->toContain('iw-clave-autorizada-123');
    $account = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->where('provider', 'imagina_whats')->sole());
    expect($account->credential('api_key'))->toBe('iw-clave-autorizada-123')
        ->and(DB::table('audit_logs')->where('action', 'channel.imagina_whats_risk_accepted')->value('changes'))->toContain('authorization');

    // Conectada la cuenta, la autorización ya no sirve otra vez.
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['authorized' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('authorized');
});

it('la autorización es de quien la hizo y de ese negocio; vence', function () {
    [$state] = iwAuthorize($this);
    iwBack($this, ['state' => $state, 'code' => 'codigo-de-whats']);

    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['authorized' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('authorized');
    $otherWs = $this->workspaceFor($this->owner, 'Otro negocio');
    $this->actingAs($this->owner)->postJson("/api/w/{$otherWs->publicId()}/channels/whatsapp/imagina-whats/check", ['authorized' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('authorized');

    $this->travel(16)->minutes();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['authorized' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('authorized');
});

it('el state de otra persona no vale; quien ya no administra el negocio vuelve con «forbidden»', function () {
    [$state] = iwAuthorize($this);
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin);
    expect(iwBack($this, ['state' => $state, 'code' => 'x']))->toContain('conexion=invalida');

    [$state] = iwAuthorize($this, $admin);
    $this->ws->users()->updateExistingPivot($admin->id, ['role' => WorkspaceRole::Marketing->value]);
    expect(iwBack($this, ['state' => $state, 'code' => 'x']))->toContain('estado=error')->toContain('motivo=forbidden');
    expect(Http::recorded(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/oauth/token'))->toHaveCount(0);
});

it('si la persona cancela allá vuelve «cancelado»; si Imagina Whats no entrega la clave, «error» con el motivo', function () {
    [$state] = iwAuthorize($this);
    expect(iwBack($this, ['state' => $state, 'error' => 'access_denied']))->toContain('estado=cancelado');

    $this->iw['token'] = Http::response(['error' => 'invalid_grant'], 400);
    [$state] = iwAuthorize($this);
    expect(iwBack($this, ['state' => $state, 'code' => 'x']))->toContain('estado=error')->toContain('motivo=exchange');

    $this->iw['token'] = fn () => throw new ConnectionException('sin red');
    [$state] = iwAuthorize($this);
    expect(iwBack($this, ['state' => $state, 'code' => 'x']))->toContain('motivo=provider');

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['authorized' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('authorized');
});

it('pegar la clave sigue funcionando y pide la clave o la autorización', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", [])->assertUnprocessable()->assertJsonValidationErrors('api_key');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['api_key' => 'iw-clave-pegada-456'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", ['api_key' => 'iw-clave-pegada-456', 'wa_account_id' => 7, 'accept_risk' => true])->assertCreated();
    expect(DB::table('audit_logs')->where('action', 'channel.imagina_whats_risk_accepted')->value('changes'))->toContain('key');
});
