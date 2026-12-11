<?php

use App\Domain\Capture\Models\WidgetWaClaim;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Recíbelo por WhatsApp» (0.30.0, W3) entre espacios de trabajo: el toque de un widget no se registra con la clave
 * del sitio de otro, y el código de un espacio de trabajo escrito al WhatsApp de otro no entrega nada.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging(); // espacio A con su WhatsApp (phone_number_id 1111)
    [$this->siteA] = $this->connectedSite($this->ws, 'tienda-a.co');
    $this->ownerB = $this->userWith2fa();
    $this->wsB = $this->workspaceFor($this->ownerB, 'Tienda B');
    [$this->siteB] = $this->connectedSite($this->wsB, 'tienda-b.co');
    app(CurrentWorkspace::class)->run($this->wsB, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->wsB->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp B',
        'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => '3333', 'identity' => '+57 301 0000000',
        'config' => ['waba_id' => '4444', 'phone_number_id' => '3333', 'access_token' => 'EAAB-token-b'],
    ]));
    $this->sent = FakeMessageDispatcher::install();
    app()->instance(CouponIssuer::class, new class implements CouponIssuer
    {
        public function issue(CouponSpec $spec): CouponIssued
        {
            return CouponIssued::query()->create([
                'workspace_id' => app(CurrentWorkspace::class)->id(), 'site_id' => $spec->siteId, 'code' => 'T-'.Str::upper(Str::random(6)),
                'contact_id' => $spec->contactId, 'source_type' => $spec->sourceType, 'source_id' => $spec->sourceId,
                'kind' => $spec->kind, 'amount' => $spec->amount, 'rules' => [], 'status' => 'active', 'expires_at' => now()->addDays(7),
            ]);
        }
    });
});

function claimTenancyTap(object $test, string $key, string $widgetId, string $code): TestResponse
{
    return $test->call('POST', "/p/{$key}/widgets/{$widgetId}/whatsapp", [], [], [],
        ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '181.50.1.9'], json_encode(['code' => $code, 'anonymous_id' => 'anon-t']));
}

function claimTenancySays(object $test, string $phoneNumberId, string $text, string $from): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'x', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneNumberId],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Luisa']]],
        'messages' => [['from' => $from, 'id' => 'wamid.T'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], (string) $body)->assertOk();
}

it('el widget de un espacio de trabajo no se registra con la clave de otro sitio, y su código no entrega nada en el WhatsApp de otro', function () {
    $base = "/api/w/{$this->ws->publicId()}/onsite";
    $widget = $this->actingAs($this->owner)->postJson("{$base}/widgets", ['name' => 'Popup A', 'kind' => 'popup'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$base}/widgets/{$widget}/activate")->assertOk();

    claimTenancyTap($this, $this->siteB->public_key, $widget, 'WACDEF34')->assertNotFound()->assertJsonPath('error', 'unknown_widget');
    expect(WidgetWaClaim::withoutWorkspaceScope()->count())->toBe(0);

    claimTenancyTap($this, $this->siteA->public_key, $widget, 'WACDEF34')->assertStatus(202);
    // El código de A escrito al WhatsApp de B: no lo encuentra (B no ve los toques de A) y no responde nada.
    claimTenancySays($this, '3333', 'Hola, quiero mi cupón (ref: WACDEF34)', '573009998877');
    expect($this->sent->dispatched)->toBe([])
        ->and(WidgetCapture::withoutWorkspaceScope()->count())->toBe(0)
        ->and(WidgetWaClaim::withoutWorkspaceScope()->sole()->status)->toBe('pending');

    // B no ve los toques de A.
    expect(app(CurrentWorkspace::class)->run($this->wsB, fn () => WidgetWaClaim::query()->count()))->toBe(0)
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => WidgetWaClaim::query()->count()))->toBe(1);
});
