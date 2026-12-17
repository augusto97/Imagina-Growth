<?php

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Los números de una cuenta de WhatsApp (0.69.0, hub/CLAUDE.md §4): nadie ve ni conecta los números de la conexión
 * de otro espacio de trabajo, y un número que ya usa otro negocio aparece como «en otro negocio» sin decir cuál ni
 * volver a registrarse en Meta.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-connections.meta.graph_url' => 'https://graph.test', 'igr-connections.meta.app_id' => '1234']);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $connection = app(CurrentWorkspace::class)->run($ws, fn () => OAuthConnection::query()->create([
            'workspace_id' => $ws->id, 'provider' => 'meta_whatsapp', 'subject' => "waba:waba-{$k}", 'status' => 'active', 'account_name' => "Negocio {$k}",
            'credentials' => ['access_token' => "EAA-token-{$k}"], 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],
            'assets' => ['whatsapp' => ['waba_id' => "waba-{$k}", 'coexistence' => false]], 'expires_at' => now()->addDays(50),
        ]));
        $this->{$k} = compact('owner', 'ws', 'connection');
    }
    // B ya usa el número 555001 (de la misma cuenta de Meta que A compartió con los dos negocios).
    app(CurrentWorkspace::class)->run($this->b['ws'], fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->b['ws']->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp de B', 'status' => 'active', 'external_id' => '555001',
    ]));
    Http::fake([
        'graph.test/v27.0/waba-a/phone_numbers*' => Http::response(['data' => [
            ['id' => '555001', 'display_phone_number' => '+57 300 5550001', 'verified_name' => 'B', 'platform_type' => 'CLOUD_API', 'status' => 'CONNECTED', 'is_on_biz_app' => false],
            ['id' => '555002', 'display_phone_number' => '+57 300 5550002', 'verified_name' => 'A', 'platform_type' => 'NOT_APPLICABLE', 'status' => 'PENDING', 'is_on_biz_app' => false],
        ]]),
        'graph.test/v27.0/waba-a/subscribed_apps' => Http::response(['data' => []]),
        'graph.test/*' => Http::response(['error' => ['message' => 'no esperado']], 500),
    ]);
});

it('un número de otro negocio sale «en otro negocio» sin decir cuál y no se vuelve a registrar', function () {
    $api = "/api/w/{$this->a['ws']->publicId()}/connections/{$this->a['connection']->publicId()}";
    $res = $this->actingAs($this->a['owner'])->getJson("{$api}/whatsapp-phones")->assertOk();
    expect(collect($res->json('data'))->pluck('state', 'id')->all())->toBe(['555002' => 'new', '555001' => 'elsewhere'])
        ->and(collect($res->json('data'))->firstWhere('id', '555001')['account_status'])->toBeNull()
        ->and($res->getContent())->not->toContain($this->b['ws']->publicId())->not->toContain('Negocio b')->not->toContain('WhatsApp de B');

    $this->actingAs($this->a['owner'])->postJson("{$api}/whatsapp-number", ['phone_number_id' => '555001'])->assertUnprocessable()->assertJsonValidationErrors('phone_number_id');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '555001/register'));
    expect(ChannelAccount::withoutWorkspaceScope()->where('external_id', '555001')->count())->toBe(1);
});

it('no deja ver ni conectar los números de la conexión de otro espacio de trabajo', function () {
    foreach ([$this->a['ws']->publicId(), $this->b['ws']->publicId()] as $ws) {
        $url = "/api/w/{$ws}/connections/{$this->b['connection']->publicId()}";
        $this->actingAs($this->a['owner'])->getJson("{$url}/whatsapp-phones")->assertNotFound();
        $this->actingAs($this->a['owner'])->postJson("{$url}/whatsapp-number", ['phone_number_id' => '555002'])->assertNotFound();
    }
    Http::assertNothingSent();
    expect(ChannelAccount::withoutWorkspaceScope()->where('external_id', '555002')->exists())->toBeFalse();
});
