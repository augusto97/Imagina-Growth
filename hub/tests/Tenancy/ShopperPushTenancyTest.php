<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Drivers\WebPushDriver;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Push\PushToken;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\PushFixtures;

/*
 * Avisos del navegador (0.57.0) entre espacios de trabajo: una suscripción, su token, su cuenta y sus cifras son solo de
 * su espacio de trabajo y su sitio. Ni el token ni el ID público de A sirven en B.
 */

uses(PushFixtures::class);

beforeEach(function () {
    $this->pushSetUp(); // espacio A: tienda.co
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->ana = $this->pushContact();
    $this->subA = $this->pushSubscription();

    $this->ownerB = $this->userWith2fa();
    $this->wsB = $this->workspaceFor($this->ownerB, 'Tienda B');
    $this->wsB->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    [$this->siteB] = $this->connectedSite($this->wsB, 'tienda-b.co');
    $this->siteB->forceFill(['plugin_version' => '0.1.20'])->save();
    ShopperPush::save($this->wsB, ['enabled' => true]);
    // El mismo navegador (mismo endpoint y aid) también acepta en la tienda B.
    $res = $this->pushSubscribe(['endpoint' => $this->subA->endpoint] + $this->pushBody(), 'https://tienda-b.co', $this->siteB->public_key)->assertCreated();
    $this->subB = app(CurrentWorkspace::class)->run($this->wsB, fn () => ShopperPush::find($this->wsB->id, $res->json('id')));
});

it('el mismo navegador en dos espacios de trabajo son dos suscripciones, cada una con su cuenta y sus llaves VAPID', function () {
    expect($this->subB->id)->not->toBe($this->subA->id)
        ->and($this->subB->workspace_id)->toBe($this->wsB->id)
        // En B ese navegador no es de nadie: Ana es de A.
        ->and($this->subB->contact_id)->toBeNull()
        ->and(ShopperPushAccounts::publicKey($this->siteB))->not->toBe(ShopperPushAccounts::publicKey($this->site))
        ->and(ShopperPush::find($this->wsB->id, $this->subA->publicId()))->toBeNull()
        ->and(ShopperPush::find($this->ws->id, $this->subB->publicId()))->toBeNull();
    expect(DB::table('consent_events')->where('workspace_id', $this->wsB->id)->count())->toBe(0);
});

it('el token de A no da de baja ni pide «avísame» en B', function () {
    $tokenA = PushToken::issue($this->site, $this->subA->publicId());
    $this->call('POST', "/p/{$this->siteB->public_key}/push/off?t={$tokenA}")->assertNoContent();
    // Un token de B que nombra la suscripción de A tampoco.
    $this->call('POST', "/p/{$this->siteB->public_key}/push/off?t=".PushToken::issue($this->siteB, $this->subA->publicId()))->assertNoContent();
    expect($this->subA->refresh()->status)->toBe('active')->and($this->subB->refresh()->status)->toBe('active');

    DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->wsB->id, 'site_id' => $this->siteB->id, 'external_id' => '88',
        'type' => 'simple', 'name' => 'Rodillo', 'permalink' => 'https://tienda-b.co/p/88', 'price' => '10000.00', 'currency' => 'COP', 'stock_status' => 'outofstock',
        'status' => 'publish', 'category_ids' => '[]', 'content_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $this->call('POST', "/p/{$this->siteB->public_key}/watch", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda-b.co'],
        json_encode(['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $tokenA]))->assertStatus(422)->assertJsonStructure(['errors' => ['push_token']]);
    expect(DB::table('product_watches')->count())->toBe(0);
});

it('un envío en A a la suscripción de B no sale, y el driver de A no llama al endpoint de B', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
    $result = app(CurrentWorkspace::class)->run($this->ws->fresh(), fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, null, Channel::Push, MessageKind::Marketing, 'flow', to: $this->subB->publicId(),
        context: ['push' => ['title' => 'Hola', 'body' => 'Mira esto']],
    )));
    expect($result->reason)->toBe(PolicyDecision::PUSH_NOT_SUBSCRIBED);

    $accountA = ShopperPushAccounts::find($this->site);
    $sent = (new WebPushDriver)->send($accountA, new OutgoingMessage('msg_x', $this->subB->publicId(), true, push: ['title' => 'Hola', 'body' => 'Mira']));
    expect($sent->ok)->toBeFalse()->and($sent->errorCode)->toBe('push_gone')
        ->and(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'fcm.googleapis.com')))->toHaveCount(0);
});

it('las cifras y el borrado de A no ven ni tocan lo de B', function () {
    $stats = $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/onsite/push')->assertOk()->json('stats');
    expect($stats['active'])->toBe(1)->and($stats['new']['cart'])->toBe(1);
    $this->actingAs($this->owner)->getJson('/api/w/'.$this->wsB->publicId().'/onsite/push')->assertNotFound(); // no es miembro de B

    app(CurrentWorkspace::class)->run($this->ws->fresh(), fn () => app(DeleteContactData::class)->handle($this->ws->fresh(), $this->ana->fresh()));
    expect(DB::table('shopper_push_subscriptions')->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(DB::table('shopper_push_subscriptions')->where('workspace_id', $this->wsB->id)->pluck('id')->all())->toBe([$this->subB->id]);
});

it('la renovación con old_endpoint solo toca la suscripción de su propio sitio', function () {
    $this->pushSubscribe(['endpoint' => 'https://fcm.googleapis.com/fcm/send/renovado-b', 'keys' => $this->browserKeys(), 'source' => 'prompt',
        'old_endpoint' => $this->subA->endpoint], 'https://tienda-b.co', $this->siteB->public_key)->assertCreated();
    expect($this->subB->refresh()->endpoint)->toBe('https://fcm.googleapis.com/fcm/send/renovado-b')
        ->and($this->subA->refresh()->endpoint)->not->toBe('https://fcm.googleapis.com/fcm/send/renovado-b')
        ->and($this->subA->contact_id)->toBe($this->ana->id);
});
