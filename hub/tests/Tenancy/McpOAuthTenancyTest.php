<?php

use App\Domain\Api\Models\ApiClient;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

require_once __DIR__.'/../Feature/Api/ApiHelpers.php';
require_once __DIR__.'/../Feature/Mcp/McpOAuthHelpers.php';

/*
 * Claude conectado con OAuth (0.34.0, A14): cada token queda atado a una persona y a un negocio. Solo ve ese negocio,
 * nadie lo aprueba en un negocio ajeno, y aprobar otro negocio desconecta el anterior.
 */
beforeEach(function () {
    apiEntitlements(perMinute: 300);
    mcpOAuthKeys();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $this->workspaceFor($owner, "Tienda {$k}")];
    }
    $this->clientId = mcpRegister($this);
});

it('el token aprobado en un negocio solo ve ese negocio', function () {
    $this->actingAs($this->a->owner);
    $access = (string) mcpExchange($this, $this->clientId, mcpCode(mcpApprove($this, $this->clientId, $this->a->ws->publicId())))->assertOk()->json('access_token');

    $text = json_encode($this->postJson('/api/mcp', mcpCall('get_setup_status'), apiHeaders($access))->assertOk()->json('result'));
    expect($text)->toContain($this->a->ws->publicId())->not->toContain($this->b->ws->publicId())
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => ApiClient::query()->count()))->toBe(0);
    $ids = array_column($this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/integrations/tokens", mcpSpa())->assertOk()->json('data'), 'id');
    expect($ids)->toBe([]);
});

it('nadie aprueba en un negocio del que no es parte', function () {
    $this->actingAs($this->a->owner)->get(mcpAuthorizeUrl($this->clientId))->assertRedirect('/conectar-mcp');
    $authToken = (string) $this->getJson('/api/mcp/oauth/request', mcpSpa())->json('auth_token');

    $this->postJson("/api/w/{$this->b->ws->publicId()}/mcp/oauth/approve", ['auth_token' => $authToken], mcpSpa())->assertNotFound();
    expect(ApiClient::withoutWorkspaceScope()->count())->toBe(0);
});

it('aprobar otro negocio desconecta el anterior y sus tokens', function () {
    $both = $this->a->owner;
    $this->b->ws->users()->attach($both->id, ['role' => WorkspaceRole::Admin->value]);
    $this->actingAs($both);
    $first = (string) mcpExchange($this, $this->clientId, mcpCode(mcpApprove($this, $this->clientId, $this->a->ws->publicId())))->assertOk()->json('access_token');

    // Con una conexión activa no se vuelve a pedir aprobar; la persona cambia de negocio desde la pantalla.
    $this->get(mcpAuthorizeUrl($this->clientId).'&prompt=consent')->assertRedirect('/conectar-mcp');
    $authToken = (string) $this->getJson('/api/mcp/oauth/request', mcpSpa())->json('auth_token');
    $url = (string) $this->postJson("/api/w/{$this->b->ws->publicId()}/mcp/oauth/approve", ['auth_token' => $authToken], mcpSpa())->assertOk()->json('redirect_url');
    $second = (string) mcpExchange($this, $this->clientId, mcpCode($url))->assertOk()->json('access_token');

    $this->postJson('/api/mcp', mcpInit(), apiHeaders($first))->assertUnauthorized();
    $text = json_encode($this->postJson('/api/mcp', mcpCall('get_setup_status'), apiHeaders($second))->assertOk()->json('result'));
    expect($text)->toContain($this->b->ws->publicId())->not->toContain($this->a->ws->publicId())
        ->and(ApiClient::withoutWorkspaceScope()->where('workspace_id', $this->a->ws->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(ApiClient::withoutWorkspaceScope()->where('workspace_id', $this->b->ws->id)->whereNull('revoked_at')->value('user_id'))->toBe($both->id);
});
