<?php

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * LinkedIn (0.66.0) no cruza negocios: la conexión, la cuenta y la página elegidas, las cuentas de leads, sus
 * formularios y su revisión, y las reglas de conversión de un destino solo se ven y se cambian desde su espacio de
 * trabajo. El aviso del webhook solo llega a las cuentas de leads de esa cuenta publicitaria. Prefijo: «lkt».
 */

beforeEach(function () {
    Queue::fake();
    Http::fake();
    config([
        'igr-connections.linkedin.client_id' => '86abc123xyz',
        'igr-connections.linkedin.client_secret' => 'li-secret-de-prueba',
        'igr-connections.linkedin.api_url' => 'https://api.linkedin.test/rest',
    ]);
    $this->owner = $this->userWith2fa();
    $this->a = $this->workspaceFor($this->owner);
    $this->bOwner = $this->userWith2fa();
    $this->b = $this->workspaceFor($this->bOwner, 'Otro negocio');
    $this->aConnection = lktConnection($this->a, '111111');
    $this->bConnection = lktConnection($this->b, '222222');
    $this->bSource = lktSource($this->b, $this->bConnection, '222222');
    $this->bDestination = app(CurrentWorkspace::class)->run($this->b, fn () => AdDestination::query()->create([
        'workspace_id' => $this->b->id, 'platform' => Platform::LinkedIn, 'name' => 'LinkedIn', 'mode' => DestinationMode::ServerOnly, 'status' => 'active',
        'oauth_connection_id' => $this->bConnection->id, 'config' => ['ad_account_id' => '222222', 'conversion_rule_purchase' => '104012'],
    ]));
    $this->apiA = "/api/w/{$this->a->publicId()}";
});

function lktConnection($ws, string $account): OAuthConnection
{
    return app(CurrentWorkspace::class)->run($ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $ws->id, 'provider' => 'linkedin', 'subject' => '', 'status' => 'active', 'account_name' => 'Cuenta '.$account,
        'scopes' => ['r_ads', 'r_organization_admin', 'r_marketing_leadgen_automation', 'rw_conversions'],
        'credentials' => ['access_token' => 'AQV-'.$account, 'refresh_token' => 'AQX-'.$account], 'expires_at' => now()->addDays(50),
        'assets' => ['linkedin' => [
            'ad_accounts' => [['id' => $account, 'urn' => 'urn:li:sponsoredAccount:'.$account, 'name' => 'Cuenta '.$account, 'currency' => 'COP', 'status' => 'ACTIVE', 'test' => false]],
            'pages' => [['id' => '9'.$account, 'urn' => 'urn:li:organization:9'.$account, 'name' => 'Página '.$account]],
            'ad_account' => 'urn:li:sponsoredAccount:'.$account, 'page' => 'urn:li:organization:9'.$account,
        ]],
    ]));
}

function lktSource($ws, OAuthConnection $connection, string $account): LeadAdSource
{
    return app(CurrentWorkspace::class)->run($ws, fn () => LeadAdSource::query()->create([
        'workspace_id' => $ws->id, 'platform' => LeadAdSource::LINKEDIN, 'external_id' => $account, 'name' => 'Cuenta '.$account,
        'oauth_connection_id' => $connection->id, 'status' => 'active', 'settings' => ['cursor_ms' => now()->getTimestampMs()],
    ]));
}

it('no elige la cuenta ni la página, ni lee los activos de la conexión de LinkedIn de otro negocio', function () {
    $conn = $this->bConnection->publicId();
    $this->actingAs($this->owner)->postJson("{$this->apiA}/connections/{$conn}/linkedin", ['ad_account' => 'urn:li:sponsoredAccount:222222', 'page' => 'urn:li:organization:9222222'])->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$this->apiA}/connections/{$conn}/assets")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->apiA}/connections/{$conn}/measurement", ['ad_account_id' => '222222'])->assertNotFound();
    $this->actingAs($this->owner)->deleteJson("{$this->apiA}/connections/{$conn}")->assertNotFound();
    // Su propia conexión no acepta la cuenta ni la página de B.
    $this->actingAs($this->owner)->postJson("{$this->apiA}/connections/{$this->aConnection->publicId()}/linkedin", ['ad_account' => 'urn:li:sponsoredAccount:222222'])->assertUnprocessable();

    expect($this->bConnection->fresh()->status)->toBe('active')->and($this->bConnection->fresh()->asset('linkedin')['page'])->toBe('urn:li:organization:9222222');
    $list = json_encode($this->actingAs($this->owner)->getJson("{$this->apiA}/connections")->assertOk()->json());
    expect($list)->not->toContain('Cuenta 222222')->not->toContain('Página 222222');
    Http::assertNothingSent();
});

it('no prende, apaga, revisa ni lee los formularios de la cuenta de leads de LinkedIn de otro negocio', function () {
    $src = $this->bSource->publicId();
    $this->actingAs($this->owner)->deleteJson("{$this->apiA}/capture/lead-ads/linkedin/{$src}")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->apiA}/capture/lead-ads/linkedin/{$src}/sync")->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$this->apiA}/capture/lead-ads/sources/{$src}/forms")->assertNotFound();
    $this->actingAs($this->owner)->putJson("{$this->apiA}/capture/lead-ads/sources/{$src}/forms/3162", ['mapping' => []])->assertNotFound();
    // Prender la cuenta publicitaria de B con la conexión de A: no está entre las autorizadas.
    $this->actingAs($this->owner)->postJson("{$this->apiA}/capture/lead-ads/linkedin", ['ad_account' => 'urn:li:sponsoredAccount:222222'])->assertUnprocessable();

    expect($this->bSource->fresh()->status)->toBe('active')
        ->and(LeadAdSource::withoutWorkspaceScope()->where('workspace_id', $this->a->id)->count())->toBe(0);
    $state = json_encode($this->actingAs($this->owner)->getJson("{$this->apiA}/capture/lead-ads")->assertOk()->json());
    expect($state)->not->toContain($src)->not->toContain('Cuenta 222222');
    Queue::assertNothingPushed();
});

it('el aviso del webhook solo llega a la cuenta de leads de esa cuenta publicitaria', function () {
    $aSource = lktSource($this->a, $this->aConnection, '111111');
    $body = (string) json_encode(['leadGenFormResponse' => 'urn:li:leadGenFormResponse:resp-77', 'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:222222'], 'leadAction' => 'CREATED']);
    $this->call('POST', '/webhooks/linkedin/leads', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => hash_hmac('sha256', 'hmacsha256='.$body, 'li-secret-de-prueba')], $body)
        ->assertOk()->assertJsonPath('queued', 1);

    $rows = LeadAdLead::withoutWorkspaceScope()->get();
    expect($rows)->toHaveCount(1)->and($rows->first()->workspace_id)->toBe($this->b->id)->and($rows->first()->source_id)->toBe($this->bSource->id)
        ->and(LeadAdLead::withoutWorkspaceScope()->where('source_id', $aSource->id)->count())->toBe(0);
});

it('no lista ni crea reglas de conversión de LinkedIn en el destino de otro negocio', function () {
    $dest = $this->bDestination->publicId();
    $this->actingAs($this->owner)->getJson("{$this->apiA}/measurement/destinations/{$dest}/linkedin-rules")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->apiA}/measurement/destinations/{$dest}/linkedin-rules", ['slot' => 'lead'])->assertNotFound();
    $this->actingAs($this->owner)->patchJson("{$this->apiA}/measurement/destinations/{$dest}", ['config' => ['conversion_rule_purchase' => '1']])->assertNotFound();

    expect(app(CurrentWorkspace::class)->run($this->b, fn () => $this->bDestination->fresh())->credential('conversion_rule_purchase'))->toBe('104012');
    Http::assertNothingSent();
});

it('no prende en un negocio la cuenta publicitaria que ya recibe sus leads en otro (0.67.0, auditoría D7.5)', function () {
    // A también autorizó en LinkedIn la cuenta 222222 (la que B ya usa para sus leads).
    $assets = $this->aConnection->assets;
    $assets['linkedin']['ad_accounts'][] = ['id' => '222222', 'urn' => 'urn:li:sponsoredAccount:222222', 'name' => 'Cuenta 222222', 'currency' => 'COP', 'status' => 'ACTIVE', 'test' => false];
    app(CurrentWorkspace::class)->run($this->a, fn () => $this->aConnection->forceFill(['assets' => $assets])->save());

    $this->actingAs($this->owner)->postJson("{$this->apiA}/capture/lead-ads/linkedin", ['ad_account' => 'urn:li:sponsoredAccount:222222'])
        ->assertUnprocessable()->assertJsonPath('errors.ad_account.0', 'Esa cuenta publicitaria ya recibe sus leads en otro espacio de trabajo.');
    expect(LeadAdSource::withoutWorkspaceScope()->where('workspace_id', $this->a->id)->count())->toBe(0)
        ->and($this->bSource->fresh()->status)->toBe('active');

    // Si B la apaga, A sí la puede usar.
    $this->bSource->forceFill(['status' => 'disabled'])->save();
    $this->actingAs($this->owner)->postJson("{$this->apiA}/capture/lead-ads/linkedin", ['ad_account' => 'urn:li:sponsoredAccount:222222'])->assertCreated();
});
