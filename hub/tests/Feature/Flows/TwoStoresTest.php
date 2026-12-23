<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Dos tiendas en el mismo negocio (0.84.0): el producto 88 de una no es el de la otra, ni el pedido 100. El mensaje, la meta y
 * las dudas sobre el pedido miran siempre la tienda del evento.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->flowWorld();
    $this->fake = FakeMessageDispatcher::install();
    $this->first = $this->site;
    [$this->second] = $this->connectedSite($this->ws);
});

function twoStoresIn($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

/** @param array<string, mixed> $settings @param list<array<string, mixed>> $nodes */
function twoStoresFlow($test, string $event, array $nodes, array $settings = []): Flow
{
    return twoStoresIn($test, function () use ($event, $nodes, $settings) {
        $edges = [];
        foreach ($nodes as $i => $node) {
            $edges[] = ['from' => $i === 0 ? 'trigger' : $nodes[$i - 1]['id'], 'to' => $node['id']];
        }
        $flow = app(SaveFlow::class)->handle(null, $settings + ['name' => 'Dos tiendas', 'trigger' => ['type' => 'event', 'event' => $event, 'filters' => []], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$nodes], 'edges' => $edges]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow;
    });
}

function twoStoresEvent($test, Site $site, string $event, array $props): void
{
    $test->site = $site;
    $test->flowEvent($event, $props);
}

it('el mensaje lleva el producto de la tienda donde pasó', function () {
    foreach ([[$this->first, 'Collar de plata', 'https://uno.co/p/88'], [$this->second, 'Silla de oficina', 'https://dos.co/p/88']] as [$site, $name, $url]) {
        DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => '88', 'type' => 'simple', 'status' => 'publish', 'content_hash' => 'x', 'name' => $name,
            'price' => '50000.00', 'permalink' => $url, 'created_at' => now(), 'updated_at' => now()]);
    }
    twoStoresFlow($this, 'product.viewed', [['id' => 'm', 'type' => 'send_email', 'config' => ['template_key' => 'browse_abandonment', 'kind' => 'marketing']]]);
    twoStoresEvent($this, $this->second, 'product.viewed', ['product_id' => '88']);
    expect($this->fake->dispatched)->toHaveCount(1)
        ->and($this->fake->dispatched[0]->context['producto'])->toMatchArray(['nombre' => 'Silla de oficina', 'url' => 'https://dos.co/p/88']);
});

it('la compra de la meta es la de la tienda donde pagó, y el mismo número en la otra no confunde', function () {
    $order = fn (Site $site, string $total, string $status) => twoStoresIn($this, fn () => Order::query()->create([
        'workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => '100', 'number' => '100', 'contact_id' => $this->contact->id, 'status' => $status,
        'is_paid' => $status === 'processing', 'currency' => 'COP', 'total' => $total, 'total_ws' => $total, 'refunded' => '0.00',
    ]));
    $order($this->first, '20000.00', 'processing');
    $this->travel(1)->minutes();
    // El pedido 100 de la otra tienda, más nuevo y cancelado.
    $order($this->second, '900000.00', 'cancelled');

    $flow = twoStoresFlow($this, 'order.created', [['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 1, 'unit' => 'days']]]], ['goal' => ['event' => 'order.paid', 'filters' => []]]);
    $snapshot = $this->orderSnapshot(['order_id' => '100', 'number' => '100']);
    twoStoresEvent($this, $this->first, 'order.created', ['order' => $snapshot]);
    twoStoresEvent($this, $this->second, 'order.created', ['order' => $snapshot]);
    $runs = fn () => twoStoresIn($this, fn () => FlowRun::query()->where('flow_id', $flow->id)->orderBy('id')->get());
    expect($runs())->toHaveCount(2);

    twoStoresEvent($this, $this->first, 'order.paid', ['order' => $snapshot]);
    [$one, $two] = $runs()->all();
    expect($one->exit_reason)->toBe('goal_reached')->and($one->context['_goal']['revenue_ws'])->toBe('20000.00')->and($two->isLive())->toBeTrue();

    // La de la segunda tienda se cierra porque su pedido sí está cancelado.
    twoStoresEvent($this, $this->second, 'order.cancelled', ['order' => $snapshot]);
    expect($runs()->last()->exit_reason)->toBe('order_closed');
});
