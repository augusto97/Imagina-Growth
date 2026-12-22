<?php

use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use App\Support\Hmac\Signature;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

/*
 * Cambiar la clave de un webhook sin cortes (0.81.0, docs/api-publica.md §9.3): durante 24 horas cada aviso va firmado con la
 * nueva y con la anterior, y a quien solo conoce la cabecera de siempre con la clave de antes se le manda otra vez.
 */
beforeEach(function () {
    apiEntitlements();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->api = fn (string $path) => '/api/w/'.$this->ws->publicId().'/'.ltrim($path, '/');
    $res = $this->actingAs($this->owner)->postJson(($this->api)('webhooks'), ['name' => 'CRM', 'url' => 'https://hooks.ejemplo.test/igr', 'events' => ['order.*']])->assertCreated();
    [$this->id, $this->old] = [$res->json('data.id'), $res->json('secret')];
    $this->sub = fn (): WebhookSubscription => app(CurrentWorkspace::class)->run($this->ws, fn () => WebhookSubscription::findByPublicId($this->id));
    $this->rotate = fn () => $this->actingAs($this->owner)->postJson(($this->api)("webhooks/{$this->id}/rotate-secret"))->assertOk();
    $this->order = fn () => event(new EventIngested($this->ws->id, $this->site->id, 'order.paid', (string) Str::uuid7(), null,
        ['event' => 'order.paid', 'occurred_at' => '2026-11-17T18:05:00-05:00', 'properties' => ['order' => ['order_id' => '1234']]]));
    // ¿Esa cabecera está firmada con esa clave?
    $this->signed = fn (HttpRequest $r, string $header, string $secret): bool => Signature::verify($r->header($header)[0] ?? null, $r->body(), [$secret]);
});

it('durante 24 horas lleva las dos firmas, cada una en su cabecera; después, solo la nueva', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    ($this->order)();
    expect(Http::recorded()[0][0]->hasHeader('X-IGR-Signature-Previous'))->toBeFalse();

    $res = ($this->rotate)();
    $new = $res->json('secret');
    expect($new)->not->toBe($this->old)->and($res->json('previous_secret_until'))->toStartWith(now()->addDay()->toDateString());
    $list = $this->getJson(($this->api)('webhooks'))->assertOk();
    expect($list->json('data.0.previous_secret_until'))->not->toBeNull()->and(json_encode($list->json()))->not->toContain($this->old)->not->toContain($new);
    // Cifrada en la base.
    expect((string) DB::table('webhook_subscriptions')->value('previous_secret'))->not->toBe('')->not->toContain($this->old);

    ($this->order)();
    Http::assertSentCount(2);
    $sent = Http::recorded()[1][0];
    expect(($this->signed)($sent, 'X-IGR-Signature', $new))->toBeTrue()
        ->and(($this->signed)($sent, 'X-IGR-Signature-Previous', $this->old))->toBeTrue()
        ->and($sent->header('X-IGR-Signature')[0])->toMatch('/^t=\d+,v1=[0-9a-f]{64}$/');

    $this->travel(WebhookSubscription::PREVIOUS_SECRET_HOURS * 60 + 1)->minutes();
    ($this->order)();
    $last = Http::recorded()[2][0];
    expect(($this->signed)($last, 'X-IGR-Signature', $new))->toBeTrue()->and($last->hasHeader('X-IGR-Signature-Previous'))->toBeFalse()
        ->and($this->getJson(($this->api)('webhooks'))->json('data.0.previous_secret_until'))->toBeNull();
    $this->artisan('igr:webhooks:prune')->assertSuccessful();
    expect(DB::table('webhook_subscriptions')->value('previous_secret'))->toBeNull();
});

it('un sistema con la clave anterior que solo mira la cabecera de siempre no pierde ningún aviso', function (int $refusal) {
    ($this->rotate)();
    Http::fake(['hooks.ejemplo.test/*' => fn (HttpRequest $r) => ($this->signed)($r, 'X-IGR-Signature', $this->old) ? Http::response('ok', 200) : Http::response('firma mala', $refusal)]);
    ($this->order)();
    Http::assertSentCount(2);
    [$first, $second] = [Http::recorded()[0][0], Http::recorded()[1][0]];
    expect($second->body())->toBe($first->body())->and($second->header('X-IGR-Delivery'))->toBe($first->header('X-IGR-Delivery'));
    expect(WebhookDelivery::withoutWorkspaceScope()->sole()->state())->toBe('ok')->and(($this->sub)()->status)->toBe('active');
})->with([401, 403, 400, 500]);

it('a un sistema caído no se le insiste el doble, y sin haber cambiado la clave tampoco', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::sequence()->push('no', 401)->push('caído', 503)->push('despacio', 429)]);
    ($this->order)();
    Http::assertSentCount(1);
    ($this->rotate)();
    ($this->order)();
    Http::assertSentCount(2);
    ($this->order)();
    Http::assertSentCount(3);
});

it('si la cambian dos veces, sirve la de justo antes', function () {
    $second = ($this->rotate)()->json('secret');
    $third = ($this->rotate)()->json('secret');
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    ($this->order)();
    $sent = Http::recorded()[0][0];
    expect(($this->signed)($sent, 'X-IGR-Signature', $third))->toBeTrue()->and(($this->signed)($sent, 'X-IGR-Signature-Previous', $second))->toBeTrue();
});

it('solo la cambia quien administra la API, y en su negocio', function () {
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing, true))->postJson(($this->api)("webhooks/{$this->id}/rotate-secret"))->assertForbidden();
    $this->flushSession();
    $stranger = $this->userWith2fa();
    $theirs = $this->workspaceFor($stranger, 'Otra tienda');
    $this->actingAs($stranger)->postJson("/api/w/{$theirs->publicId()}/webhooks/{$this->id}/rotate-secret")->assertNotFound();
    expect(($this->sub)()->previous_secret)->toBeNull();
});
