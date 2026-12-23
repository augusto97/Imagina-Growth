<?php

/**
 * Datos de la tienda que llegan tarde (0.84.0, S3 y S36 de la auditoría): los que esperaban la respuesta sobre otra dirección o
 * los que el plugin guardó mientras el hub no respondía. Cuentan en las ventas y en el perfil, pero no le escriben a nadie por
 * algo de hace días ni mandan a los anuncios lo que ya no reciben.
 */

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Jobs\EnterFlowJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Flows\Support\FlowFixtures;
use Tests\Support\MeasurementFixtures;

uses(FlowFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    $this->flowWorld();
});

function lateEvent($test, string $event, CarbonInterface $at, array $props, string $source = 'server', ?Contact $contact = null): void
{
    $envelope = ['occurred_at' => $at->toIso8601String(), 'source' => ['type' => $source]] + $test->envelope($test->site, $event, $props, [
        'identity' => ['email' => 'ana@ejemplo.com'], 'context' => ['consent' => ['analytics' => true, 'marketing' => true, 'source' => 'complianz']],
    ]);
    event(new EventIngested($test->ws->id, $test->site->id, $event, (string) $envelope['event_id'], ($contact ?? $test->contact)->id, $envelope));
}

it('un pedido de hace más de tres días no empieza automatizaciones; uno de hoy sí', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $flow = app(SaveFlow::class)->handle(null, [
            'name' => 'Gracias por tu compra', 'trigger' => ['type' => 'event', 'event' => 'order.paid', 'filters' => []], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'tag', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'hours']]]], 'edges' => [['from' => 'trigger', 'to' => 'tag']]],
        ])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
    Queue::fake([EnterFlowJob::class]);
    lateEvent($this, 'order.paid', now()->subHours(73), ['order' => $this->orderSnapshot()]);
    Queue::assertNotPushed(EnterFlowJob::class);
    lateEvent($this, 'order.paid', now()->subHours(20), ['order' => $this->orderSnapshot()]);
    Queue::assertPushed(EnterFlowJob::class, 1);
    // Lo que pasa en el hub no llega tarde.
    lateEvent($this, 'order.paid', now()->subDays(5), ['order' => $this->orderSnapshot()], 'hub', $this->flowContact('luis@ejemplo.com', '+573009876543'));
    Queue::assertPushed(EnterFlowJob::class, 2);
});

it('a Meta y a TikTok no se manda una compra de hace más de seis días, que ya no reciben', function () {
    foreach ([Platform::Meta, Platform::TikTok, Platform::Google] as $platform) {
        $this->destination($this->ws, $platform);
    }
    Queue::fake([DeliverConversion::class]);
    $sent = fn () => Queue::pushed(DeliverConversion::class)->map(fn (DeliverConversion $j) => $j->target)->unique()->sort()->values()->all();

    lateEvent($this, 'order.paid', now()->subDays(8), ['order' => $this->orderSnapshot()]);
    expect($sent())->not->toContain('meta_capi')->not->toContain('tiktok_events')->not->toContain('ga4');
    lateEvent($this, 'order.paid', now()->subDays(1), ['order' => $this->orderSnapshot(['order_id' => '1300'])]);
    expect($sent())->toContain('meta_capi', 'tiktok_events', 'ga4');
});
