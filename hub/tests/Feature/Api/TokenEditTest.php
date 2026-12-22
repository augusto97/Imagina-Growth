<?php

use App\Domain\Api\Models\ApiClient;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/ApiHelpers.php';

/*
 * Vencimiento y edición de un token de la API (0.81.0, docs/api-publica.md §1): el token no cambia, así que lo conectado
 * sigue igual; lo que cambia son sus permisos, su nombre y hasta cuándo sirve.
 */
beforeEach(function () {
    apiEntitlements();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = '/api/w/'.$this->ws->publicId().'/integrations/tokens';
    $this->create = function (array $extra = []): array {
        $res = $this->actingAs($this->owner)->postJson($this->url, $extra + ['name' => 'Zapier', 'scopes' => ['contacts:read']])->assertCreated();

        return [$res->json('data.id'), $res->json('token'), $res->json('data')];
    };
    $this->call = fn (string $token, string $path = 'contacts') => $this->withToken($token)->getJson('/api/v1/'.$path);
});

it('con vencimiento sirve todo ese día en la hora del negocio y después responde que venció', function () {
    $this->travelTo('2027-03-10 12:00:00');
    [$id, $token, $data] = ($this->create)(['expires_on' => '2027-03-20']);
    // Fin del día en Bogotá.
    expect($data['expires_at'])->toStartWith('2027-03-21T04:59:59');
    $this->travelTo('2027-03-21 04:30:00');
    ($this->call)($token)->assertOk();
    $this->travelTo('2027-03-21 05:00:01');
    ($this->call)($token)->assertUnauthorized()->assertJsonPath('error.code', 'token_expired');

    // Con una fecha nueva vuelve a servir, sin cambiar el token; sin fecha, no vence.
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$id}", ['name' => 'Zapier', 'scopes' => ['contacts:read'], 'expires_on' => null])->assertOk()->assertJsonPath('data.expires_at', null);
    ($this->call)($token)->assertOk();
});

it('sin vencimiento sigue como siempre', function () {
    [, $token, $data] = ($this->create)();
    expect($data['expires_at'])->toBeNull()->and($data['editable'])->toBeTrue();
    $this->travel(400)->days();
    ($this->call)($token)->assertOk();
});

it('editar cambia los permisos al instante y queda en el registro', function () {
    [$id, $token] = ($this->create)();
    ($this->call)($token, 'orders')->assertForbidden();
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$id}", ['name' => 'Zapier pedidos', 'scopes' => ['orders:read'], 'expires_on' => now()->addMonth()->toDateString()])
        ->assertOk()->assertJsonPath('data.name', 'Zapier pedidos')->assertJsonPath('data.scopes', ['orders:read']);
    ($this->call)($token, 'orders')->assertOk();
    ($this->call)($token)->assertForbidden();
    $row = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/audit-logs")->json('data'))->firstWhere('action', 'api_token.updated');
    expect($row['label'])->toBe('Cambió un token de la API')->and(collect($row['changes'])->pluck('label'))->toContain('Permisos', 'Vence');
});

it('uno del servidor MCP conserva su alcance', function () {
    [$id] = ($this->create)(['kind' => 'mcp', 'scopes' => ['analytics:read']]);
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$id}", ['name' => 'Claude', 'scopes' => ['segments:read'], 'expires_on' => null])->assertOk()
        ->assertJsonPath('data.scopes', ['segments:read', 'mcp']);
});

it('no acepta fechas pasadas ni muy lejanas, ni editar uno revocado o de un producto de Imagina', function () {
    foreach ([now()->subDays(2)->toDateString(), now()->addYears(6)->toDateString(), 'mañana'] as $day) {
        $this->actingAs($this->owner)->postJson($this->url, ['name' => 'Zapier', 'scopes' => ['contacts:read'], 'expires_on' => $day])->assertUnprocessable()->assertJsonValidationErrors('expires_on');
    }
    $edit = fn (string $id) => $this->actingAs($this->owner)->patchJson("{$this->url}/{$id}", ['name' => 'Otro', 'scopes' => ['contacts:pii'], 'expires_on' => null]);
    [$revoked] = ($this->create)();
    $this->deleteJson("{$this->url}/{$revoked}")->assertOk();
    $edit($revoked)->assertUnprocessable();
    [$product] = ($this->create)();
    ApiClient::withoutWorkspaceScope()->whereKey(substr($product, 4))->update(['preset' => 'crm']);
    $edit($product)->assertUnprocessable();
    expect(DB::table('api_clients')->where('name', 'Otro')->exists())->toBeFalse();
});

it('los vencidos no cuentan para el máximo, y solo edita quien administra la API en su negocio', function () {
    [$id] = ($this->create)(['expires_on' => now()->addDay()->toDateString()]);
    $ws = $this->ws->id;
    DB::table('api_clients')->insert(array_map(fn (int $i) => ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws, 'name' => "T{$i}", 'kind' => 'token', 'scopes' => '[]', 'created_at' => now(), 'updated_at' => now()], range(1, 49)));
    $new = ['name' => 'Otro más', 'scopes' => ['contacts:read']];
    $this->postJson($this->url, $new)->assertUnprocessable();
    $this->travel(3)->days();
    $this->actingAs($this->owner)->postJson($this->url, $new)->assertCreated();

    $body = ['name' => 'Ajeno', 'scopes' => ['contacts:read'], 'expires_on' => null];
    $this->flushSession();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing, true))->patchJson("{$this->url}/{$id}", $body)->assertForbidden();
    $this->flushSession();
    $stranger = $this->userWith2fa();
    $this->actingAs($stranger)->patchJson('/api/w/'.$this->workspaceFor($stranger, 'Otra')->publicId()."/integrations/tokens/{$id}", $body)->assertNotFound();
});
