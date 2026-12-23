<?php

use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\AttributeOrder;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Listeners\ConversionRouter;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\DestinationEvents;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\MeasurementFixtures;

uses(MeasurementFixtures::class);

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa());
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
});

function measurementLiveOrderPaid($test, array $context = [], string $type = 'server'): array
{
    return $test->envelope($test->site, 'order.paid', ['order' => $test->orderSnapshot()], [
        'source' => ['type' => $type],
        'identity' => ['email' => 'ana@ejemplo.com', 'anonymous_id' => 'anon-1'],
        'context' => array_replace_recursive(['consent' => ['analytics' => true, 'marketing' => true, 'source' => 'complianz'], 'ad_cookies' => ['fbp' => 'fb.1.1.2']], $context),
    ]);
}

it('encola la conversión de cada destino activo en su cola con el event_id del evento', function () {
    Queue::fake();
    $this->destination($this->ws, Platform::Meta);
    $this->destination($this->ws, Platform::TikTok);
    $event = measurementLiveOrderPaid($this);
    $this->postSigned($this->site, $this->secret, [$event]);
    $this->runWorker();

    Queue::assertPushedOn('conversions:meta', DeliverConversion::class, fn (DeliverConversion $j) => $j->payload['event_id'] === $event['event_id'] && $j->payload['event_name'] === 'Purchase');
    Queue::assertPushedOn('conversions:tiktok', DeliverConversion::class, fn (DeliverConversion $j) => $j->payload['event_id'] === $event['event_id']);
    Queue::assertPushed(AttributeOrder::class);
    expect(DeliverConversion::class)->toImplement(ShouldBeEncrypted::class);
});

it('respeta el consentimiento: en modo estricto exige marketing = true', function () {
    Queue::fake();
    $this->ws->forceFill(['settings' => ['consent_mode' => 'strict'] + $this->ws->settings])->save();
    $this->destination($this->ws, Platform::Meta);
    $this->postSigned($this->site, $this->secret, [measurementLiveOrderPaid($this, ['consent' => ['marketing' => false]])]);
    $this->runWorker();
    $noContext = measurementLiveOrderPaid($this);
    unset($noContext['context']['consent']);
    $this->postSigned($this->site, $this->secret, [array_replace($noContext, ['event_id' => (string) Str::uuid7()])]);
    $this->runWorker();
    Queue::assertNotPushed(DeliverConversion::class);

    // Modo informado: sin consentimiento explícito sí se envía; con «no» explícito, no.
    $this->ws->forceFill(['settings' => ['consent_mode' => 'informed'] + $this->ws->settings])->save();
    $this->postSigned($this->site, $this->secret, [array_replace($noContext, ['event_id' => (string) Str::uuid7()])]);
    $this->runWorker();
    Queue::assertPushed(DeliverConversion::class, 1);
});

it('según el sitio (por defecto): estricto si el evento viene de un sitio con banner, informado si no', function () {
    Queue::fake();
    expect($this->ws->setting('consent_mode'))->toBe('auto');
    $this->destination($this->ws, Platform::Meta);
    $send = function (array $consent) {
        $event = measurementLiveOrderPaid($this);
        $event['event_id'] = (string) Str::uuid7();
        $event['context']['consent'] = $consent;
        $this->postSigned($this->site, $this->secret, [$event]);
        $this->runWorker();
    };
    // Con banner y sin decisión del visitante: estricto, no se envía.
    $send(['analytics' => false, 'marketing' => false, 'source' => 'complianz']);
    // Sin banner y sin rechazo explícito… el plugin manda marketing=false por defecto: tampoco.
    $send(['analytics' => true, 'marketing' => false, 'source' => 'none']);
    Queue::assertNotPushed(DeliverConversion::class);
    // Con banner y marketing aceptado: sí.
    $send(['analytics' => true, 'marketing' => true, 'source' => 'complianz']);
    Queue::assertPushed(DeliverConversion::class, 1);
});

it('no envía eventos importados, ni desactivados en el destino, ni de destinos pausados', function () {
    Queue::fake();
    $this->destination($this->ws, Platform::Meta, ['events_enabled' => ['product.viewed']]);
    $this->destination($this->ws, Platform::TikTok, ['status' => 'paused']);
    $this->postSigned($this->site, $this->secret, [
        measurementLiveOrderPaid($this),
        array_replace(measurementLiveOrderPaid($this), ['event_id' => (string) Str::uuid7(), 'source' => ['type' => 'import', 'platform' => 'woocommerce', 'site_id' => $this->site->publicId(), 'sdk' => 'connector/0.1.0']]),
    ]);
    $this->runWorker();
    Queue::assertNotPushed(DeliverConversion::class);
});

it('envía eventos del navegador con el mismo event_id que el píxel (deduplicación)', function () {
    Queue::fake();
    $this->destination($this->ws, Platform::Meta);
    $view = $this->envelope($this->site, 'product.viewed', ['product_id' => '88', 'name' => 'Pintura', 'price' => '150000.00', 'currency' => 'COP'], [
        'source' => ['type' => 'browser', 'sdk' => 'tracker/0.1.0'],
        'identity' => ['anonymous_id' => 'anon-9', 'session_id' => 's9'],
        'context' => ['page' => ['url' => 'https://tienda.co/producto/pintura/'], 'consent' => ['analytics' => true, 'marketing' => true]],
    ]);
    $body = json_encode(['k' => $this->site->public_key, 'events' => [$view]]);
    $this->call('POST', '/v1/b', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Android)', 'REMOTE_ADDR' => '181.50.1.2'], $body)->assertStatus(202);
    $this->runWorker();

    Queue::assertPushed(DeliverConversion::class, fn (DeliverConversion $j) => $j->payload['event_name'] === 'ViewContent'
        && $j->payload['event_id'] === $view['event_id']
        && $j->payload['user_data']['client_ip_address'] === '181.50.1.2'
        && $j->payload['user_data']['client_user_agent'] === 'Mozilla/5.0 (Android)');
});

it('no encola dos veces el mismo evento aunque la ingesta lo publique de nuevo', function () {
    $this->travelTo('2026-11-17T18:10:00-05:00'); // cinco minutos después de la compra de ejemplo
    Queue::fake();
    $this->destination($this->ws, Platform::Meta);
    $router = app(ConversionRouter::class);
    $event = $this->paidEvent($this->ws, $this->site->id);
    $router->handle($event);
    $router->handle($event);
    Queue::assertPushed(DeliverConversion::class, 1);
});

it('nunca usa los destinos de otro espacio de trabajo', function () {
    Queue::fake();
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra tienda');
    $this->destination($other, Platform::Meta);
    $this->postSigned($this->site, $this->secret, [measurementLiveOrderPaid($this)]);
    $this->runWorker();
    Queue::assertNotPushed(DeliverConversion::class);
});

it('sin un destino que envíe el evento no consulta nada (0.42.0, rendimiento)', function () {
    Queue::fake();
    $router = app(ConversionRouter::class);
    $event = $this->paidEvent($this->ws, $this->site->id);
    $router->handle($event); // la primera vez arma la lista de eventos (una consulta) y la deja en la caché

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $router->handle($event);
    $router->handle($event);
    expect($queries)->toBe(0);
    Queue::assertNotPushed(DeliverConversion::class);
});

it('al crear, apagar o cambiar los eventos de un destino se renueva la lista (0.42.0)', function () {
    $this->travelTo('2026-11-17T18:10:00-05:00'); // cinco minutos después de la compra de ejemplo
    Queue::fake();
    $router = app(ConversionRouter::class);
    $router->handle($this->paidEvent($this->ws, $this->site->id));
    expect(DestinationEvents::of($this->ws->id))->toBe([]);

    $destination = $this->destination($this->ws, Platform::Meta);
    expect(DestinationEvents::of($this->ws->id))->toContain('order.paid');
    $router->handle($this->paidEvent($this->ws, $this->site->id));
    Queue::assertPushed(DeliverConversion::class, 1);

    app(CurrentWorkspace::class)->run($this->ws, fn () => $destination->forceFill(['events_enabled' => ['form.submitted']])->save());
    expect(DestinationEvents::of($this->ws->id))->not->toContain('order.paid');

    app(CurrentWorkspace::class)->run($this->ws, fn () => $destination->forceFill(['events_enabled' => null, 'status' => 'paused'])->save());
    expect(DestinationEvents::of($this->ws->id))->toBe([]);

    app(CurrentWorkspace::class)->run($this->ws, fn () => $destination->forceFill(['status' => 'active'])->save());
    expect(DestinationEvents::of($this->ws->id))->toContain('order.paid');
    app(CurrentWorkspace::class)->run($this->ws, fn () => $destination->delete());
    expect(DestinationEvents::of($this->ws->id))->toBe([]);
});

it('en modo completo GA4 no recibe otra vez la vista que ya mandó el navegador; en los demás modos la manda el servidor (0.76.0)', function () {
    $this->travelTo('2026-11-17T18:10:00-05:00');
    $view = fn (string $event, array $consent) => new EventIngested($this->ws->id, $this->site->id, $event, (string) Str::uuid7(), null, [
        'event' => $event, 'event_id' => 'x', 'occurred_at' => now()->toIso8601String(), 'source' => ['type' => 'browser'],
        'identity' => ['anonymous_id' => 'anon-1'], 'context' => ['consent' => $consent],
        'properties' => $event === 'product.viewed' ? ['product_id' => '88', 'name' => 'Pintura', 'price' => '150000', 'currency' => 'COP'] : ['page_type' => 'home'],
    ]);
    $sent = function (array $mode, string $platform = 'google') use ($view) {
        $consent = ['analytics' => true, 'marketing' => true, 'source' => 'complianz'];
        Queue::fake();
        app(CurrentWorkspace::class)->run($this->ws, function () use ($mode, $platform) {
            AdDestination::query()->delete();
            $this->destination($this->ws, Platform::from($platform), $mode + ['events_enabled' => ['page.viewed', 'product.viewed', 'order.paid']]);
        });
        foreach (['page.viewed', 'product.viewed'] as $event) {
            app(ConversionRouter::class)->handle($view($event, $consent));
        }

        return Queue::pushed(DeliverConversion::class)->map(fn (DeliverConversion $j) => $j->payload['events'][0]['name'] ?? $j->payload['event_name'])->all();
    };
    $full = ['mode' => DestinationMode::Full, 'pixel_id' => 'G-ABC123'];

    expect($sent($full))->toBe([])
        // El píxel del sitio es de otro GA4, o no lo hay: el servidor es el único que la cuenta.
        ->and($sent(['pixel_id' => 'G-OTRO'] + $full))->toBe(['page_view', 'view_item'])
        ->and($sent(['mode' => DestinationMode::ServerOnly] + $full))->toBe(['page_view', 'view_item'])
        ->and($sent(['mode' => DestinationMode::WithPixel] + $full))->toBe(['page_view', 'view_item'])
        // Meta descarta el repetido por el event_id: sigue saliendo por los dos lados.
        ->and($sent(['mode' => DestinationMode::Full, 'pixel_id' => '123456789012345'], 'meta'))->toBe(['PageView', 'ViewContent']);

    // La compra sigue saliendo por el servidor: GA4 la deduplica por el número del pedido.
    Queue::fake();
    app(CurrentWorkspace::class)->run($this->ws, function () use ($full) {
        AdDestination::query()->delete();
        $this->destination($this->ws, Platform::Google, $full);
    });
    app(ConversionRouter::class)->handle($this->paidEvent($this->ws, $this->site->id));
    Queue::assertPushed(DeliverConversion::class, fn (DeliverConversion $j) => ($j->payload['events'][0]['name'] ?? null) === 'purchase');
});
