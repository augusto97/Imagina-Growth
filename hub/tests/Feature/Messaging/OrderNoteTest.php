<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Models\Flow;
use App\Domain\Measurement\Jobs\AttributeOrder;
use App\Domain\Messaging\Attribution\NoteAttributedOrder;
use App\Domain\Messaging\Models\Message;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * La nota en el pedido de WooCommerce cuando la venta vino de un mensaje (0.45.0): al atribuir el pedido a un mensaje,
 * el hub manda `order.add_note` (privada) con de dónde vino la venta, una sola vez por pedido. Sin mensaje, con el sitio
 * desconectado o sin la versión del plugin, no llama al sitio.
 */
beforeEach(function () {
    $this->setUpMessaging();
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => $this->site->forceFill(['plugin_version' => '0.1.14'])->save());
    $this->at = CarbonImmutable::parse('2026-11-17 15:00:00', 'America/Bogota');
    $this->commands = [];
    $this->siteOk = true;
    Http::fake(['tienda.co/wp-json/*' => function (HttpRequest $r) {
        $this->commands[] = json_decode($r->body(), true);

        return $this->siteOk ? Http::response(['ok' => true, 'data' => ['note_id' => '77']]) : Http::response(['ok' => false, 'error' => ['code' => 'boom']], 500);
    }]);
});

function onMessage($test, array $attrs): Message
{
    return ($test->in)(function () use ($test, $attrs) {
        $m = new Message;
        $m->forceFill($attrs + [
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow', 'status' => 'delivered', 'queued_at' => $test->at->subDays(2),
            'clicked_at' => $test->at->subHours(3),
        ])->save();

        return $m;
    });
}

function onOrder($test, string $external): Order
{
    return ($test->in)(function () use ($test, $external) {
        $o = new Order;
        $o->forceFill(['workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => $external, 'status' => 'processing', 'currency' => 'COP',
            'contact_id' => $test->contact->id, 'is_paid' => true, 'total' => '150000', 'created_at' => $test->at, 'updated_at' => $test->at])->save();

        return $o;
    });
}

function runAttribution($test, string $external): void
{
    ($test->in)(fn () => app()->call([new AttributeOrder($test->ws->id, $test->site->id, $external), 'handle']));
}

it('deja una nota privada en el pedido con la automatización y el canal, una sola vez', function () {
    $flow = ($this->in)(fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Carrito abandonado', 'status' => 'active', 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned']]));
    onMessage($this, ['flow_id' => $flow->id]);
    $order = onOrder($this, '1001');

    runAttribution($this, '1001');

    expect($this->commands)->toHaveCount(1)
        ->and($this->commands[0]['command'])->toBe('order.add_note')
        ->and($this->commands[0]['args'])->toBe([
            'order_id' => '1001',
            'note' => 'Venta atribuida a Imagina Growth: automatización «Carrito abandonado» por WhatsApp.',
            'customer_note' => false,
        ])
        ->and(Cache::has(NoteAttributedOrder::key($this->ws->id, $order->id)))->toBeTrue();

    // Otra vuelta de la atribución (el pedido se actualiza) no repite la nota.
    runAttribution($this, '1001');
    expect($this->commands)->toHaveCount(1);
});

it('dice la campaña, el chat o el mensaje según de dónde vino, y el correo en palabras', function () {
    $campaign = ($this->in)(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Black Friday', 'channel' => 'email', 'status' => 'sent']));
    $byCampaign = onMessage($this, ['source_type' => 'campaign', 'campaign_id' => $campaign->id, 'channel' => 'email', 'provider' => 'ses']);
    $byChat = onMessage($this, ['source_type' => 'inbox', 'kind' => 'service']);
    $other = onMessage($this, ['source_type' => 'lead', 'channel' => 'sms', 'provider' => 'twilio']);

    [$a, $b, $c] = ($this->in)(fn () => [
        NoteAttributedOrder::text('Tu Marca', $byCampaign), NoteAttributedOrder::text('Tu Marca', $byChat), NoteAttributedOrder::text('Tu Marca', $other),
    ]);
    expect($a)->toBe('Venta atribuida a Tu Marca: campaña «Black Friday» por correo.')
        ->and($b)->toBe('Venta atribuida a Tu Marca: enlace enviado en el chat por WhatsApp.')
        ->and($c)->toBe('Venta atribuida a Tu Marca: mensaje por SMS.');
});

it('no llama al sitio sin mensaje atribuido, con el sitio desconectado o sin la versión del plugin', function () {
    onOrder($this, '2001');
    runAttribution($this, '2001');
    expect($this->commands)->toBe([]);

    onMessage($this, []);
    ($this->in)(fn () => Site::query()->whereKey($this->site->id)->update(['status' => Site::STATUS_DISCONNECTED]));
    onOrder($this, '2002');
    runAttribution($this, '2002');
    expect($this->commands)->toBe([]);

    ($this->in)(fn () => Site::query()->whereKey($this->site->id)->update(['status' => Site::STATUS_CONNECTED, 'plugin_version' => null]));
    onOrder($this, '2003');
    runAttribution($this, '2003');
    expect($this->commands)->toBe([]);
});

it('si el sitio falla no marca el pedido como anotado, así un reintento la deja', function () {
    onMessage($this, []);
    $order = onOrder($this, '3001');
    $this->siteOk = false;

    runAttribution($this, '3001');
    expect($this->commands)->toHaveCount(1)
        ->and(Cache::has(NoteAttributedOrder::key($this->ws->id, $order->id)))->toBeFalse();

    $this->siteOk = true;
    ($this->in)(fn () => app()->call([new NoteAttributedOrder($this->ws->id, $order->id), 'handle']));
    expect($this->commands)->toHaveCount(2)
        ->and($this->commands[1]['args']['note'])->toBe('Venta atribuida a Imagina Growth: mensaje por WhatsApp.')
        ->and(Cache::has(NoteAttributedOrder::key($this->ws->id, $order->id)))->toBeTrue();
});
