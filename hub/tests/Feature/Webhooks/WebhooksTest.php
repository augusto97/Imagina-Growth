<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\WebhookBacklog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use App\Support\Hmac\Signature;
use App\Support\Net\HostResolver;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

// Webhooks salientes (M19): firma, sin datos personales por defecto, reintentos, pausa, reenvío y prueba.
beforeEach(function () {
    apiEntitlements();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->api = fn (string $path) => '/api/w/'.$this->ws->publicId().'/'.ltrim($path, '/');
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->orderPaid = fn (?string $contactId = null, string $eventId = '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7a') => new EventIngested(
        $this->ws->id, $this->site->id, 'order.paid', $eventId, $contactId,
        ['event' => 'order.paid', 'occurred_at' => '2026-11-17T18:05:00-05:00', 'properties' => ['order' => [
            'order_id' => '1234', 'totals' => ['total' => '282000.00'], 'billing' => ['email' => 'ana@ejemplo.com', 'phone' => '3001234567', 'city' => 'Manizales'],
        ]]],
    );
    $this->subscribe = function (array $events = ['order.*'], bool $pii = false): array {
        $res = $this->actingAs($this->owner)->postJson(($this->api)('webhooks'), ['name' => 'CRM', 'url' => 'https://hooks.ejemplo.test/igr', 'events' => $events, 'include_pii' => $pii])->assertCreated();

        return [$res->json('data.id'), $res->json('secret')];
    };
});

it('crea la suscripción con el secreto una sola vez y solo para quien administra la API', function () {
    [$id, $secret] = ($this->subscribe)();
    expect($secret)->toStartWith('whsec_');
    $list = $this->actingAs($this->owner)->getJson(($this->api)('webhooks'))->assertOk();
    expect($list->json('data.0.id'))->toBe($id)->and(json_encode($list->json()))->not->toContain($secret);

    $viewer = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($viewer)->getJson(($this->api)('webhooks'))->assertForbidden();
    $this->actingAs($this->owner)->postJson(($this->api)('webhooks'), ['url' => 'https://hooks.ejemplo.test', 'events' => ['order.inventado']])->assertUnprocessable();
});

it('firma cada entrega con el esquema del connector y no manda datos personales por defecto', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    [, $secret] = ($this->subscribe)();
    event(($this->orderPaid)());

    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $request) use ($secret) {
        $body = $request->body();

        return Signature::verify($request->header('X-IGR-Signature')[0] ?? null, $body, [$secret])
            && $request->header('X-IGR-Event')[0] === 'order.paid'
            && str_starts_with($request->header('X-IGR-Delivery')[0], 'whd_')
            && ! str_contains($body, 'ana@ejemplo.com') && ! str_contains($body, '3001234567')
            && json_decode($body, true)['data']['order']['totals']['total'] === '282000.00'
            && json_decode($body, true)['workspace_id'] === $this->ws->publicId();
    });
    $delivery = WebhookDelivery::withoutWorkspaceScope()->sole();
    expect($delivery->state())->toBe('ok')->and($delivery->status_code)->toBe(200);
    // El mismo evento no se entrega dos veces.
    event(($this->orderPaid)());
    Http::assertSentCount(1);
});

it('el texto de una reseña y quién la firmó solo salen con los datos personales activados (0.78.0)', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    $review = fn (string $id) => event(new EventIngested($this->ws->id, $this->site->id, 'review.submitted', $id, null, [
        'event' => 'review.submitted', 'occurred_at' => '2026-11-17T18:05:00-05:00',
        'properties' => ['product_id' => '88', 'rating' => 5, 'review_id' => '901', 'body' => 'Mi número es 3001234567', 'author_name' => 'Ana Ruiz'],
    ]));
    ($this->subscribe)(['review.*']);
    $review('0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7c');
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => json_decode($r->body(), true)['data'] === ['product_id' => '88', 'rating' => 5, 'review_id' => '901']);

    ($this->subscribe)(['review.*'], true);
    $review('0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7d');
    Http::assertSent(fn (HttpRequest $r) => (json_decode($r->body(), true)['data']['author_name'] ?? null) === 'Ana Ruiz');
});

it('con include_pii manda el bloque de contacto y los datos completos', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    ($this->subscribe)(['order.paid'], true);
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'email' => 'ana@ejemplo.com', 'first_name' => 'Ana']));
    event(($this->orderPaid)($contact->id));
    Http::assertSent(fn (HttpRequest $r) => json_decode($r->body(), true)['contact']['email'] === 'ana@ejemplo.com'
        && json_decode($r->body(), true)['data']['order']['billing']['email'] === 'ana@ejemplo.com');
});

it('reintenta con espera creciente y vuelve a activa al responder bien', function () {
    $this->freezeSecond(); // next_attempt_at se guarda en segundos: sin fracción, la espera mide 60 exactos
    Http::fakeSequence('hooks.ejemplo.test/*')->push('caído', 500)->push('ok', 200);
    [$id] = ($this->subscribe)();
    event(($this->orderPaid)());

    $sub = ($this->in)(fn () => WebhookSubscription::findByPublicId($id));
    expect($sub->status)->toBe('failing')->and($sub->consecutive_failures)->toBe(1);
    $retry = WebhookDelivery::withoutWorkspaceScope()->where('attempt', 2)->sole();
    expect($retry->kind)->toBe('retry')->and($retry->state())->toBe('pending')
        ->and((int) round(now()->diffInSeconds($retry->next_attempt_at)))->toBe(60);

    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($retry->refresh()->state())->toBe('pending'); // aún no toca
    $this->travel(61)->seconds();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($retry->refresh()->state())->toBe('ok');
    $sub->refresh();
    expect($sub->status)->toBe('active')->and($sub->consecutive_failures)->toBe(0)->and($sub->last_success_at)->not->toBeNull();
});

it('un corte no apaga el webhook: guarda lo que pasa, prueba cada tanto y al volver sale todo', function () {
    config(['igr.webhooks.hold_after_failures' => 2]);
    $this->freezeSecond();
    $up = false;
    Http::fake(['hooks.ejemplo.test/*' => function () use (&$up) {
        return $up ? Http::response('ok', 200) : Http::response('caído', 503);
    }]);
    [$id] = ($this->subscribe)();
    $ids = array_map(fn (int $i) => '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7'.$i, range(1, 5));
    event(($this->orderPaid)(null, $ids[0]));
    event(($this->orderPaid)(null, $ids[1]));
    // Dejó de enviar: lo que pasa en el corte queda guardado, sin tocar el sistema caído.
    event(($this->orderPaid)(null, $ids[2]));
    event(($this->orderPaid)(null, $ids[3]));
    Http::assertSentCount(2);
    $show = fn () => collect($this->actingAs($this->owner)->getJson(($this->api)('webhooks'))->json('data'))->firstWhere('id', $id);
    expect($show())->toMatchArray(['status' => 'failing', 'holding' => true, 'waiting' => 3, 'next_probe_at' => now()->addMinutes(5)->toIso8601String()]);
    $log = $this->actingAs($this->owner)->getJson(($this->api)('webhooks/'.$id.'/deliveries'))->json('data');
    expect($log[0]['state'])->toBe('held')->and($log[0]['error'])->toBeNull();
    expect($this->actingAs($this->owner)->getJson(($this->api)('webhooks/'.$id.'/deliveries?status=failed'))->json('data'))->toHaveCount(2);

    // Un reintento que tocaba también espera, y a los 5 minutos se prueba con uno solo.
    $this->travel(2)->minutes();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    Http::assertSentCount(2);
    expect($show()['waiting'])->toBe(4);
    $this->travel(3)->minutes();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    Http::assertSentCount(3);
    expect($show())->toMatchArray(['status' => 'failing', 'waiting' => 4]);

    // Volvió: la siguiente prueba lo dice y en el minuto que sigue sale lo guardado, cada evento una vez.
    $up = true;
    $this->travel(5)->minutes();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($show())->toMatchArray(['status' => 'active', 'holding' => false, 'waiting' => 3, 'consecutive_failures' => 0, 'failing_since' => null]);
    event(($this->orderPaid)(null, $ids[4]));
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($show()['waiting'])->toBe(0);
    $ok = WebhookDelivery::withoutWorkspaceScope()->where('status_code', 200)->pluck('event_id')->sort()->values()->all();
    expect($ok)->toBe($ids);
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    Http::assertSentCount(8); // 2 fallos, 1 prueba fallida y los 5 eventos
});

it('avisa a los dueños una vez si el corte sigue, y solo lo pausa tras días sin responder', function () {
    config(['igr.webhooks.hold_after_failures' => 1]);
    $sent = [];
    app()->instance(MessageDispatcher::class, new class($sent) implements MessageDispatcher
    {
        public function __construct(public array &$sent) {}

        public function dispatch(OutboundMessage $message): DispatchResult
        {
            $this->sent[] = $message;

            return DispatchResult::queued('msg_1');
        }
    });
    $up = false;
    Http::fake(['hooks.ejemplo.test/*' => function () use (&$up) {
        return $up ? Http::response('ok', 200) : Http::response('caído', 503);
    }]);
    [$id] = ($this->subscribe)();
    $sub = fn () => ($this->in)(fn () => WebhookSubscription::findByPublicId($id));
    event(($this->orderPaid)());
    $this->travel(30)->minutes();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($sent)->toBe([]);
    foreach ([45, 60, 60] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('igr:webhooks:retry')->assertSuccessful();
    }
    expect($sent)->toHaveCount(1)->and($sent[0]->to)->toBe($this->owner->email)
        ->and($sent[0]->context['aviso']['resumen'])->toContain('No se pierde nada')->and($sent[0]->context['aviso']['url'])->toEndWith('/integraciones')
        ->and($sub()->status)->toBe('failing');

    $this->travel(72)->hours();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($sub()->status)->toBe('paused')->and($sub()->paused_reason)->toBe('failing')->and($sent)->toHaveCount(2)
        ->and($sent[1]->context['aviso']['resumen'])->toContain('72 horas');
    // En pausa ya no guarda ni prueba.
    $calls = count(Http::recorded());
    event(($this->orderPaid)(null, '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b73'));
    $this->travel(2)->hours();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect(Http::recorded())->toHaveCount($calls);

    // Al reactivarlo empieza de cero y sale lo que había quedado guardado.
    $up = true;
    $this->actingAs($this->owner)->patchJson(($this->api)('webhooks/'.$id), ['status' => 'active'])->assertOk()
        ->assertJsonPath('data.consecutive_failures', 0)->assertJsonPath('data.paused_reason', null)->assertJsonPath('data.waiting', 1);
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($sub()->status)->toBe('active')->and($sub()->backlog_since)->toBeNull()->and(Http::recorded())->toHaveCount($calls + 1);
});

it('con poco movimiento, lo que agotó sus reintentos sin una sola respuesta buena se guarda en vez de perderse', function (int $code, string $state) {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('no', $code)]);
    [$id] = ($this->subscribe)();
    event(($this->orderPaid)());
    foreach ([1, 5, 30, 120, 720] as $minutes) {
        $this->travel($minutes * 60 + 1)->seconds();
        $this->artisan('igr:webhooks:retry')->assertSuccessful();
    }
    Http::assertSentCount(6);
    // Un 422 es que ese contenido no lo acepta: el sistema está vivo y no hay nada que esperar.
    expect(WebhookDelivery::withoutWorkspaceScope()->orderByDesc('id')->first()->state())->toBe($state)
        ->and(($this->in)(fn () => WebhookSubscription::findByPublicId($id))->waits())->toBe($state === 'held');
})->with([[503, 'held'], [422, 'failed']]);

it('una prueba que sale bien suelta lo guardado, y cambiar la dirección empieza de cero', function () {
    config(['igr.webhooks.hold_after_failures' => 1]);
    Http::fakeSequence('hooks.ejemplo.test/*')->push('caído', 500)->whenEmpty(Http::response('ok', 200));
    Http::fake(['nuevo.ejemplo.test/*' => Http::response('caído', 500)]);
    [$id] = ($this->subscribe)();
    event(($this->orderPaid)());
    $sub = fn () => ($this->in)(fn () => WebhookSubscription::findByPublicId($id));
    expect($sub()->waits())->toBeTrue();
    $this->actingAs($this->owner)->postJson(($this->api)('webhooks/'.$id.'/ping'))->assertOk()->assertJsonPath('data.state', 'ok');
    expect($sub()->status)->toBe('active')->and($sub()->waits())->toBeFalse();
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($sub()->backlog_since)->toBeNull()->and(WebhookDelivery::withoutWorkspaceScope()->where('attempt', 2)->sole()->state())->toBe('ok');

    $this->actingAs($this->owner)->patchJson(($this->api)('webhooks/'.$id), ['url' => 'https://nuevo.ejemplo.test/x'])->assertOk();
    event(($this->orderPaid)(null, '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b71'));
    expect($sub()->waits())->toBeTrue();
    $this->actingAs($this->owner)->patchJson(($this->api)('webhooks/'.$id), ['url' => 'https://hooks.ejemplo.test/otra'])->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.waiting', 1);
    $this->artisan('igr:webhooks:retry')->assertSuccessful();
    expect($sub()->backlog_since)->toBeNull();
});

it('«Reenviar los que fallaron desde…» manda solo lo que nunca llegó, una vez y con el mismo cuerpo', function () {
    [$id] = ($this->subscribe)();
    $sub = ($this->in)(fn () => WebhookSubscription::findByPublicId($id));
    $row = fn (string $event, int $attempt, ?int $status, ?string $error, string $at, string $kind = 'event', array $more = []) => WebhookDelivery::withoutWorkspaceScope()->create($more + [
        'workspace_id' => $this->ws->id, 'subscription_id' => $sub->id, 'event' => 'order.paid', 'event_id' => $event, 'payload' => '{"id":"'.$event.'"}',
        'attempt' => $attempt, 'kind' => $kind, 'status_code' => $status, 'error' => $error, 'created_at' => $at,
    ]);
    $row('viejo', 1, 500, 'HTTP 500', now()->subDays(3)->toDateTimeString());
    $row('perdido', 1, 500, 'HTTP 500', now()->subHours(5)->toDateTimeString());
    $row('perdido', 2, null, 'paused', now()->subHours(4)->toDateTimeString(), 'retry');
    $row('llego', 1, 500, 'HTTP 500', now()->subHours(5)->toDateTimeString());
    $row('llego', 2, 200, null, now()->subHours(4)->toDateTimeString(), 'retry');
    $row('espera', 1, 500, 'HTTP 500', now()->subHours(1)->toDateTimeString());
    $row('espera', 2, null, null, now()->subHours(1)->toDateTimeString(), 'retry', ['next_attempt_at' => now()->addHour()]);
    $row('prueba', 1, 500, 'HTTP 500', now()->subHours(1)->toDateTimeString(), 'ping');

    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    $url = ($this->api)('webhooks/'.$id.'/replay-failed');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($viewer)->postJson($url, ['since' => now()->subDay()->toIso8601String()])->assertForbidden();
    $this->actingAs($this->owner)->postJson($url, ['since' => now()->addDay()->toIso8601String()])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson($url, ['since' => now()->subDay()->toIso8601String()])->assertOk()->assertJsonPath('queued', 1)->assertJsonPath('more', false)->assertJsonPath('data.waiting', 0);
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => $r->body() === '{"id":"perdido"}' && $r->header('X-IGR-Attempt')[0] === '3');
    // Ya llegó: repetirlo no reenvía nada.
    $this->actingAs($this->owner)->postJson($url, ['since' => now()->subDay()->toIso8601String()])->assertOk()->assertJsonPath('queued', 0);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'webhook.replayed')->count())->toBe(1);

    $this->actingAs($this->owner)->patchJson(($this->api)('webhooks/'.$id), ['status' => 'paused'])->assertOk();
    $this->actingAs($this->owner)->postJson($url, ['since' => now()->subDays(5)->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('since');
});

it('lo guardado sale de a poco para no tumbar al que acaba de volver', function () {
    $this->freezeSecond();
    [$id] = ($this->subscribe)();
    $sub = ($this->in)(fn () => WebhookSubscription::findByPublicId($id));
    foreach (range(1, 5) as $i) {
        WebhookDelivery::withoutWorkspaceScope()->create(['workspace_id' => $this->ws->id, 'subscription_id' => $sub->id, 'event' => 'order.paid', 'event_id' => 'e'.$i,
            'payload' => '{}', 'attempt' => 1, 'kind' => 'event', 'error' => 'held', 'created_at' => now()->subMinutes(10 - $i)]);
    }
    WebhookBacklog::mark($sub->id, now()->subMinutes(9));
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    expect(WebhookBacklog::drain($sub->refresh(), 2))->toBe(2)->and(WebhookBacklog::waiting($sub->refresh()))->toBe(3)
        ->and(WebhookBacklog::drain($sub, 2))->toBe(2)->and(WebhookBacklog::drain($sub->refresh(), 2))->toBe(1)
        ->and($sub->refresh()->backlog_since)->toBeNull();
    Http::assertSentCount(5);
});

it('reenvía una entrega con el mismo cuerpo y envía una prueba al instante', function () {
    Http::fakeSequence('hooks.ejemplo.test/*')->push('no', 500)->push('ok', 200)->push('ok', 200);
    [$id] = ($this->subscribe)();
    event(($this->orderPaid)());
    $first = WebhookDelivery::withoutWorkspaceScope()->where('attempt', 1)->sole();

    $replay = $this->actingAs($this->owner)->postJson(($this->api)('webhook-deliveries/whd_'.$first->id.'/replay'))->assertOk();
    expect($replay->json('data.kind'))->toBe('replay')->and($replay->json('data.state'))->toBe('ok')->and($replay->json('data.attempt'))->toBe(3);
    $bodies = collect(Http::recorded())->map(fn ($pair) => json_decode($pair[0]->body(), true)['id'])->all();
    expect($bodies)->toBe([$first->event_id, $first->event_id]);

    $this->actingAs($this->owner)->postJson(($this->api)('webhooks/'.$id.'/ping'))->assertOk()->assertJsonPath('data.state', 'ok')->assertJsonPath('data.event', 'webhook.ping');
    $log = $this->actingAs($this->owner)->getJson(($this->api)('webhooks/'.$id.'/deliveries'))->assertOk()->json('data');
    expect(collect($log)->pluck('kind')->all())->toBe(['ping', 'replay', 'retry', 'event']);
    expect($this->actingAs($this->owner)->getJson(($this->api)('webhooks/'.$id.'/deliveries?status=failed'))->json('data'))->toHaveCount(1);
});

it('avisa contact.created una sola vez por contacto nuevo', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    ($this->subscribe)(['contact.created']);
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana']));
    event(($this->orderPaid)($contact->id));
    event(($this->orderPaid)($contact->id, '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b79'));
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => json_decode($r->body(), true)['event'] === 'contact.created'
        && json_decode($r->body(), true)['data']['contact_id'] === $contact->publicId());
});

it('con contact.created suscrito, un contacto que no es nuevo no vuelve a tocar la base en cada evento', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    ($this->subscribe)(['contact.created']);
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana']));
    $this->travel(10)->minutes();
    $reads = 0;
    DB::listen(function ($q) use (&$reads): void {
        if (str_contains($q->sql, 'from `contacts`')) {
            $reads++;
        }
    });
    foreach (range(1, 10) as $i) {
        event(($this->orderPaid)($contact->id, (string) Str::uuid7()));
    }
    expect($reads)->toBe(1);
    Http::assertNothingSent();
});

it('las URL deben ser HTTPS y públicas', function () {
    config(['igr.webhooks.allow_private_urls' => false]);
    foreach (['http://hooks.ejemplo.com/x', 'https://localhost/x', 'https://10.0.0.5/x', 'https://127.0.0.1/x'] as $url) {
        $this->actingAs($this->owner)->postJson(($this->api)('webhooks'), ['url' => $url, 'events' => ['order.paid']])->assertUnprocessable()->assertJsonValidationErrors('url');
    }
});

it('una URL que hoy resuelve a la red interna no recibe la entrega (S5: DNS al enviar, también IPv6)', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    ($this->subscribe)();
    config(['igr.webhooks.allow_private_urls' => false]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34', 'fd00::7'];
        }
    });
    event(($this->orderPaid)());

    Http::assertNothingSent();
    expect(WebhookDelivery::withoutWorkspaceScope()->where('attempt', 1)->sole()->error)->toBe('url_not_public');
});

it('Zapier, Make y n8n se suscriben por la API y datos personales exigen contacts:pii', function () {
    [$token] = apiToken($this->ws, ['webhooks:manage']);
    $this->postJson('/api/v1/webhooks', ['url' => 'https://hooks.zapier.test/x', 'events' => ['lead.*'], 'include_pii' => true], apiHeaders($token))
        ->assertForbidden()->assertJsonPath('error.code', 'missing_scope');
    $res = $this->postJson('/api/v1/webhooks', ['url' => 'https://hooks.zapier.test/x', 'events' => ['lead.*']], apiHeaders($token))->assertCreated();
    expect($res->json('data.secret'))->toStartWith('whsec_')->and($res->json('data.name'))->toBe('Zapier');
    expect($this->getJson('/api/v1/webhooks', apiHeaders($token))->json('data'))->toHaveCount(1);
    $this->deleteJson('/api/v1/webhooks/'.$res->json('data.id'), [], apiHeaders($token))->assertNoContent();
    expect(($this->in)(fn () => WebhookSubscription::query()->count()))->toBe(0);
});
