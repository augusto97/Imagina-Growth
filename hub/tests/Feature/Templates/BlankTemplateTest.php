<?php

use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «En blanco» abre el editor sin crear nada (0.84.0): la plantilla nace con el primer guardado. Antes, abrirla y salir
 * dejaba una vacía en la lista, y además salía al elegir el mensaje de una campaña.
 */

beforeEach(function () {
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->url = "/api/w/{$this->ws->publicId()}/templates";
    $this->marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
});

it('da lo que el editor necesita para empezar y no crea nada', function () {
    DB::table('channel_accounts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'Tienda', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    $wa = $this->actingAs($this->marketing)->getJson("{$this->url}/blank?channel=whatsapp")->assertOk()->json();
    expect($wa['id'])->toBe('')->and($wa['channel'])->toBe('whatsapp')->and($wa['status'])->toBe('draft')->and($wa['name'])->toBe('')
        ->and($wa['wa_numbers']['official'])->toBeTrue()->and($wa['wa_compose'])->toMatchArray(['footer' => null, 'buttons' => []])->and($wa['checks'])->toBe([]);

    $sms = $this->actingAs($this->marketing)->getJson("{$this->url}/blank?channel=sms")->assertOk()->json();
    expect($sms['sms_limits']['link_length'])->toBeGreaterThan(0)->and($sms['sms_allow_multipart'])->toBeFalse();

    expect(Template::withoutGlobalScopes()->where('workspace_id', $this->ws->id)->count())->toBe(0);
    $this->actingAs($this->marketing)->getJson("{$this->url}/blank?channel=fax")->assertUnprocessable();
    $this->actingAs($this->viewer)->getJson("{$this->url}/blank?channel=email")->assertForbidden();
});

it('crearla ya lista pasa por la misma revisión que marcarla después', function () {
    $sinBaja = ['channel' => 'email', 'name' => 'Promo', 'category' => 'marketing', 'subject' => 'Hola', 'body_html' => '<body><p>Compra ya</p></body>'];
    $this->actingAs($this->marketing)->postJson($this->url, $sinBaja + ['status' => 'ready'])->assertUnprocessable()->assertJsonValidationErrors(['status']);
    expect(Template::withoutGlobalScopes()->where('workspace_id', $this->ws->id)->count())->toBe(0);

    $this->actingAs($this->marketing)->postJson($this->url, $sinBaja)->assertCreated()->assertJsonPath('status', 'draft');
    $this->actingAs($this->marketing)->postJson($this->url, ['channel' => 'sms', 'name' => 'Aviso', 'category' => 'utility', 'body_text' => 'Tu pedido salió.', 'status' => 'ready'])
        ->assertCreated()->assertJsonPath('status', 'ready');
});
