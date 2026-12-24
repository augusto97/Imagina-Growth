<?php

use App\Domain\Api\Models\ApiClient;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

require_once __DIR__.'/../Api/ApiHelpers.php';
require_once __DIR__.'/McpOAuthHelpers.php';

/*
 * El servidor MCP con OAuth (0.34.0, A14; docs/api-publica.md §11): Claude o ChatGPT (0.90.0) se agrega como conector personalizado
 * con la URL, la persona entra, elige el negocio y aprueba; el token queda atado a esa persona y a ese negocio, con lo que
 * su rol permite. El token `igr_…` del espacio de trabajo sigue funcionando.
 */
beforeEach(function () {
    apiEntitlements(perMinute: 300);
    mcpOAuthKeys();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
});

it('publica los metadatos de OAuth y el 401 del MCP dice dónde están', function () {
    $this->getJson('/.well-known/oauth-protected-resource/api/mcp')->assertOk()
        ->assertJsonPath('resource', url('/api/mcp'))
        ->assertJsonPath('scopes_supported', ['mcp:use']);
    $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
        ->assertJsonPath('token_endpoint', url('/oauth/token'))
        ->assertJsonPath('registration_endpoint', url('/oauth/register'))
        ->assertJsonPath('code_challenge_methods_supported', ['S256']);

    $res = $this->postJson('/api/mcp', mcpInit())->assertUnauthorized();
    expect($res->headers->get('WWW-Authenticate'))->toContain('resource_metadata="')->toContain('/.well-known/oauth-protected-resource/api/mcp');
    // La API pública sigue con su encabezado de siempre y no acepta tokens OAuth.
    expect($this->getJson('/api/v1/me')->assertUnauthorized()->headers->get('WWW-Authenticate'))->toBe('Bearer');
});

it('conecta Claude de punta a punta y el token sirve solo en el MCP', function () {
    $clientId = mcpRegister($this);
    $this->actingAs($this->owner);
    $this->getJson('/api/mcp/oauth/request', mcpSpa())->assertNotFound();

    $this->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
    $pending = $this->getJson('/api/mcp/oauth/request', mcpSpa())->assertOk()
        ->assertJsonPath('client.name', 'Claude')
        ->assertJsonPath('redirect_host', 'claude.ai')
        ->assertJsonPath('connected', null);
    $url = (string) $this->postJson("/api/w/{$this->ws->publicId()}/mcp/oauth/approve", ['auth_token' => $pending->json('auth_token')], mcpSpa())->assertOk()->json('redirect_url');
    expect($url)->toStartWith(MCP_REDIRECT.'?code=')->toContain('state=st1');

    $tokens = mcpExchange($this, $clientId, mcpCode($url))->assertOk();
    $access = (string) $tokens->json('access_token');
    expect($tokens->json('refresh_token'))->toBeString()->and($tokens->json('expires_in'))->toBeLessThanOrEqual(3600);

    $this->postJson('/api/mcp', mcpInit(), apiHeaders($access))->assertOk()->assertJsonPath('result.serverInfo.name', 'Imagina Growth');
    $this->getJson('/api/v1/me', apiHeaders($access))->assertUnauthorized();

    $client = ApiClient::withoutWorkspaceScope()->where('oauth_client_id', $clientId)->firstOrFail();
    expect($client->workspace_id)->toBe($this->ws->id)
        ->and($client->user_id)->toBe($this->owner->id)
        ->and($client->kind)->toBe('mcp')
        ->and($client->scopes)->toEqualCanonicalizing(['mcp', 'analytics:read', 'segments:read', 'contacts:read', 'contacts:pii', 'campaigns:write', 'agent:read', 'agent:write', 'leads:read', 'leads:write'])
        ->and($client->last_used_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'mcp.oauth_connected')->exists())->toBeTrue();

    // La lista de «API e integraciones» dice quién lo conectó.
    $row = collect($this->getJson("/api/w/{$this->ws->publicId()}/integrations/tokens", mcpSpa())->assertOk()->json('data'))->firstWhere('id', $client->publicId());
    expect($row['oauth'])->toBeTrue()->and($row['connected_by'])->toBe($this->owner->name);

    // Claude renueva el token sin que la persona vuelva a aprobar.
    $renewed = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens->json('refresh_token')], ['Accept' => 'application/json'])->assertOk();
    $this->postJson('/api/mcp', mcpInit(), apiHeaders((string) $renewed->json('access_token')))->assertOk();
    // Con una conexión activa, volver a autorizar no pide aprobar de nuevo.
    expect((string) $this->get(mcpAuthorizeUrl($clientId))->assertRedirect()->headers->get('Location'))->toStartWith(MCP_REDIRECT.'?code=');
});

it('quien no ha entrado va a ingresar y vuelve a la autorización', function () {
    $clientId = mcpRegister($this);
    $this->get(mcpAuthorizeUrl($clientId))->assertRedirect('/login?next=%2Fconectar-mcp');

    $this->actingAs($this->owner);
    $resume = (string) $this->getJson('/api/mcp/oauth/request', mcpSpa())->assertOk()->json('resume_url');
    expect($resume)->toStartWith('/oauth/authorize?')->toContain('client_id='.$clientId);
    $this->get($resume)->assertRedirect('/conectar-mcp');
    $this->getJson('/api/mcp/oauth/request', mcpSpa())->assertOk()->assertJsonPath('client.name', 'Claude');
});

it('un permiso que no existía cuando se conectó no llega solo: se aprueba al volver a conectar', function () {
    $clientId = mcpRegister($this);
    $this->actingAs($this->owner);
    $access = (string) mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $this->ws->publicId())))->assertOk()->json('access_token');
    // Así quedó una conexión hecha antes de la 0.90.0.
    $client = ApiClient::withoutWorkspaceScope()->firstOrFail();
    $client->forceFill(['scopes' => array_values(array_diff($client->scopes, ['leads:read', 'leads:write']))])->save();
    $this->postJson('/api/mcp', mcpCall('list_leads'), apiHeaders($access))->assertOk()->assertJsonPath('result.isError', true);
    $this->postJson('/api/mcp', mcpCall('list_segments'), apiHeaders($access))->assertOk()->assertJsonPath('result.isError', false);

    // Volver a conectarla muestra la pantalla otra vez, con lo que ya tenía; al aprobar queda la misma conexión, con los leads.
    $this->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
    $before = $this->getJson('/api/mcp/oauth/request', mcpSpa())->assertOk()->assertJsonPath('connected.workspace', $this->ws->publicId())->json('connected.scopes');
    expect($before)->toContain('analytics:read')->not->toContain('leads:read');
    $again = (string) mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $this->ws->publicId())))->assertOk()->json('access_token');
    expect(ApiClient::withoutWorkspaceScope()->sole()->id)->toBe($client->id)
        ->and($client->refresh()->scopes)->toContain('leads:read', 'leads:write')
        ->and(DB::table('audit_logs')->where('action', 'mcp.oauth_connected')->count())->toBe(2);
    $this->postJson('/api/mcp', mcpCall('list_leads'), apiHeaders($again))->assertOk()->assertJsonPath('result.isError', false);
    // Con todo al día no se pregunta de nuevo.
    expect((string) $this->get(mcpAuthorizeUrl($clientId))->assertRedirect()->headers->get('Location'))->toStartWith(MCP_REDIRECT.'?code=');
});

it('a quien ya no es del negocio le vuelve a salir la pantalla para elegir otro', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $clientId = mcpRegister($this);
    $this->actingAs($marketing);
    mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $this->ws->publicId())))->assertOk();
    $this->ws->users()->detach($marketing->id);

    $this->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
});

it('el registro dinámico solo acepta Claude, ChatGPT y los clientes locales', function () {
    $this->postJson('/oauth/register', ['client_name' => 'Otro', 'redirect_uris' => ['https://malo.test/cb']])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => ['http://localhost:33418/callback']])->assertSuccessful();
    $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.com/api/mcp/auth_callback']])->assertSuccessful();
    $this->postJson('/oauth/register', ['client_name' => 'ChatGPT', 'redirect_uris' => ['https://chatgpt.com/volver']])->assertSuccessful();
    $this->postJson('/oauth/register', ['client_name' => 'ChatGPT', 'redirect_uris' => ['https://chatgpt.com.malo.test/volver']])->assertStatus(400);
});

it('el texto con el que ChatGPT comprueba el dominio sale solo si está configurado', function () {
    $this->get('/.well-known/openai-apps-challenge')->assertNotFound();
    config(['mcp.openai_challenge' => ' abc-123 ']);
    $res = $this->get('/.well-known/openai-apps-challenge')->assertOk();
    expect($res->getContent())->toBe('abc-123')->and((string) $res->headers->get('Content-Type'))->toStartWith('text/plain');
});

it('cancelar vuelve a Claude con access_denied y sin conexión', function () {
    $clientId = mcpRegister($this);
    $this->actingAs($this->owner)->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
    $authToken = (string) $this->getJson('/api/mcp/oauth/request', mcpSpa())->json('auth_token');

    $url = (string) $this->postJson('/api/mcp/oauth/deny', ['auth_token' => $authToken], mcpSpa())->assertOk()->json('redirect_url');
    expect($url)->toStartWith(MCP_REDIRECT)->toContain('error=access_denied')->toContain('state=st1')
        ->and(ApiClient::withoutWorkspaceScope()->count())->toBe(0);
    $this->postJson("/api/w/{$this->ws->publicId()}/mcp/oauth/approve", ['auth_token' => $authToken], mcpSpa())->assertStatus(422)->assertJsonPath('error', 'expired');
});

it('no aprueba con otro auth_token, sin el plan con MCP ni la solicitud de otra persona', function () {
    $clientId = mcpRegister($this);
    $this->actingAs($this->owner)->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
    $this->postJson("/api/w/{$this->ws->publicId()}/mcp/oauth/approve", ['auth_token' => 'otro'], mcpSpa())->assertStatus(422);

    $this->get(mcpAuthorizeUrl($clientId));
    $authToken = (string) $this->getJson('/api/mcp/oauth/request', mcpSpa())->json('auth_token');
    apiEntitlements(deny: ['mcp']);
    $this->postJson("/api/w/{$this->ws->publicId()}/mcp/oauth/approve", ['auth_token' => $authToken], mcpSpa())->assertStatus(402);
    apiEntitlements();

    // La solicitud queda en la sesión de quien la empezó: otra persona del equipo no la ve ni la aprueba.
    $this->get(mcpAuthorizeUrl($clientId));
    $authToken = (string) $this->getJson('/api/mcp/oauth/request', mcpSpa())->json('auth_token');
    $other = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($other);
    $this->getJson('/api/mcp/oauth/request', mcpSpa())->assertNotFound();
    $this->postJson("/api/w/{$this->ws->publicId()}/mcp/oauth/approve", ['auth_token' => $authToken], mcpSpa())->assertStatus(422);
    expect(ApiClient::withoutWorkspaceScope()->count())->toBe(0);
});

it('puede lo que el rol de la persona permite y deja de servir si sale del equipo', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $clientId = mcpRegister($this);
    $this->actingAs($viewer);
    $access = (string) mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $this->ws->publicId())))->assertOk()->json('access_token');

    expect(ApiClient::withoutWorkspaceScope()->where('user_id', $viewer->id)->value('scopes'))->toEqualCanonicalizing(['mcp', 'analytics:read']);
    $this->postJson('/api/mcp', mcpCall('list_segments'), apiHeaders($access))->assertOk()->assertJsonPath('result.isError', true);
    $this->postJson('/api/mcp', mcpCall('list_leads'), apiHeaders($access))->assertOk()->assertJsonPath('result.isError', true);

    $this->ws->users()->detach($viewer->id);
    $this->postJson('/api/mcp', mcpInit(), apiHeaders($access))->assertUnauthorized()->assertJsonPath('error.code', 'token_revoked');
});

it('un asesor lo conecta con lo suyo: sus leads, sus tareas y el agente, sin las cifras del negocio', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $clientId = mcpRegister($this);
    $this->actingAs($agent);
    $access = (string) mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $this->ws->publicId())))->assertOk()->json('access_token');

    expect(ApiClient::withoutWorkspaceScope()->where('user_id', $agent->id)->value('scopes'))->toEqualCanonicalizing(['mcp', 'leads:read', 'leads:write', 'agent:read', 'agent:write']);
    $this->postJson('/api/mcp', mcpCall('list_leads'), apiHeaders($access))->assertOk()->assertJsonPath('result.isError', false);
    foreach (['get_kpis', 'get_setup_status', 'list_delivery_issues'] as $tool) {
        $res = $this->postJson('/api/mcp', mcpCall($tool), apiHeaders($access))->assertOk()->assertJsonPath('result.isError', true);
        expect((string) $res->json('result.content.0.text'))->toContain('Tu rol');
    }
});

it('quien no es del equipo no puede conectarlo a ese negocio', function () {
    $clientId = mcpRegister($this);
    $this->actingAs($this->userWith2fa())->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
    $authToken = (string) $this->getJson('/api/mcp/oauth/request', mcpSpa())->json('auth_token');
    expect($this->postJson("/api/w/{$this->ws->publicId()}/mcp/oauth/approve", ['auth_token' => $authToken], mcpSpa())->status())->toBeIn([403, 404])
        ->and(ApiClient::withoutWorkspaceScope()->count())->toBe(0);
});

it('el estudio del agente dice cómo conectarlo, también a un asesor', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $base = "/api/w/{$this->ws->publicId()}";
    $this->actingAs($agent)->getJson("{$base}/agent/settings")->assertOk()->assertJsonPath('can_manage', false)
        ->assertJsonPath('mcp', ['url' => url('/api/mcp'), 'in_plan' => true]);
    apiEntitlements(deny: ['mcp']);
    $this->actingAs($this->owner)->getJson("{$base}/agent/settings")->assertOk()->assertJsonPath('mcp.in_plan', false);

    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->getJson("{$base}/ai/settings")->assertOk()->assertJsonPath('mcp.can_connect', true);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$base}/ai/settings")->assertOk()->assertJsonPath('mcp.can_connect', false);
});

it('revocar la conexión deja sin servir el token y la renovación', function () {
    $clientId = mcpRegister($this);
    $this->actingAs($this->owner);
    $tokens = mcpExchange($this, $clientId, mcpCode(mcpApprove($this, $clientId, $this->ws->publicId())))->assertOk();
    $client = ApiClient::withoutWorkspaceScope()->firstOrFail();

    $this->deleteJson("/api/w/{$this->ws->publicId()}/integrations/tokens/{$client->publicId()}", [], mcpSpa())->assertSuccessful();
    $this->postJson('/api/mcp', mcpInit(), apiHeaders((string) $tokens->json('access_token')))->assertUnauthorized();
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens->json('refresh_token')], ['Accept' => 'application/json'])
        ->assertStatus(400);
    // Sin conexión activa, autorizar de nuevo pide aprobar otra vez.
    $this->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
});

it('el token igr_ del espacio de trabajo sigue funcionando en el MCP', function () {
    [$token] = apiToken($this->ws, ['analytics:read'], 'mcp', 'Claude');
    $this->postJson('/api/mcp', mcpInit(), apiHeaders($token))->assertOk()->assertJsonPath('result.serverInfo.name', 'Imagina Growth');
    $this->postJson('/api/mcp', mcpInit(), apiHeaders('no-es-un-token'))->assertUnauthorized();
});

it('igr:mcp:keys crea las llaves solo si faltan', function () {
    config(['passport.private_key' => null, 'passport.public_key' => null]);
    $dir = sys_get_temp_dir().'/igr-mcp-keys-'.bin2hex(random_bytes(4));
    mkdir($dir);
    Passport::loadKeysFrom($dir);
    try {
        $this->artisan('igr:mcp:keys')->assertSuccessful();
        $private = (string) file_get_contents($dir.'/oauth-private.key');
        expect($private)->toContain('PRIVATE KEY')->and(is_file($dir.'/oauth-public.key'))->toBeTrue();

        $this->artisan('igr:mcp:keys')->assertSuccessful();
        expect(file_get_contents($dir.'/oauth-private.key'))->toBe($private);

        unlink($dir.'/oauth-public.key');
        $this->artisan('igr:mcp:keys')->assertSuccessful();
        expect(is_file($dir.'/oauth-public.key'))->toBeTrue()->and(file_get_contents($dir.'/oauth-private.key'))->not->toBe($private);
    } finally {
        Passport::loadKeysFrom(storage_path());
        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }
});
