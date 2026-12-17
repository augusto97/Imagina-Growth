<?php

use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Support\TemplateContext;
use App\Domain\Identity\SiteToken;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
});

/** Un pedido pagado de Ana con dos productos del catálogo; devuelve su ID. */
function reorderPaidOrder($test, string $paidAt, array $lines, string $status = 'completed'): string
{
    $order = strtoupper((string) Str::ulid());
    DB::table('orders')->insert(['id' => $order, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) random_int(10000, 99999),
        'contact_id' => $test->contact->id, 'status' => $status, 'is_paid' => true, 'paid_at' => $paidAt, 'currency' => 'COP', 'subtotal' => 300000, 'total' => 300000,
        'items_count' => count($lines), 'created_at' => $paidAt, 'updated_at' => $paidAt]);
    foreach ($lines as [$product, $variation, $name, $qty, $price]) {
        DB::table('order_items')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'order_id' => $order, 'external_product_id' => $product,
            'external_variation_id' => $variation, 'name' => $name, 'qty' => $qty, 'unit_price' => $price, 'line_total' => $qty * $price]);
    }

    return $order;
}

function reorderProduct($test, string $id, string $name): void
{
    DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => $id,
        'type' => 'simple', 'name' => $name, 'permalink' => "https://tienda.co/p/{$id}", 'image_url' => "https://tienda.co/img/{$id}.jpg", 'price' => '10000',
        'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => md5($id)]);
}

/** Lo que lleva el enlace firmado `?igr_cart=` que arma el carrito en la tienda. */
function reorderPayload($test, string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return (array) SiteToken::verify($test->site, (string) $query['igr_cart'], now()->getTimestamp());
}

it('«Repite tu pedido en un clic» de la reposición arma el último pedido pagado en la tienda, no la portada', function () {
    reorderProduct($this, '88', 'Concentrado Perro Adulto 8 kg');
    reorderProduct($this, '91', 'Snack dental');
    reorderPaidOrder($this, '2026-08-01 10:00:00', [['12', null, 'Pedido viejo', 1, 50000]]);
    reorderPaidOrder($this, '2026-10-01 10:00:00', [['88', '880', 'Concentrado Perro Adulto 8 kg', 2, 120000], ['91', null, 'Snack dental', 3, 20000]]);
    reorderPaidOrder($this, '2026-10-20 10:00:00', [['99', null, 'Devuelto', 1, 90000]], 'refunded');

    $this->travelTo(CarbonImmutable::parse('2026-11-12 08:00:00', 'America/Bogota'));
    $fake = FakeMessageDispatcher::install();
    app(CurrentWorkspace::class)->run($this->ws, function () {
        app(CreateFlowFromLibrary::class)->handle('replenishment', true);
        $this->contact->forceFill(['orders_count' => 2, 'expected_next_order_at' => CarbonImmutable::parse('2026-11-17 12:00:00', 'America/Bogota')->utc()])->save();
    });

    $this->artisan('igr:flows:date-triggers', ['--now' => CarbonImmutable::parse('2026-11-12 10:05:00', 'America/Bogota')->toIso8601String()])->assertSuccessful();
    $this->artisan('igr:flows:tick')->assertSuccessful();

    expect($fake->dispatched)->toHaveCount(1);
    $context = $fake->dispatched[0]->context;
    expect($context['carrito']['url_restaurar'])->toStartWith('https://')->toContain('?igr_cart=')
        ->and($context['carrito']['items'][0]['nombre'])->toBe('Concentrado Perro Adulto 8 kg')
        ->and($context['carrito']['items'][0]['imagen'])->toBe('https://tienda.co/img/88.jpg')
        ->and($context['producto']['nombre'])->toBe('Concentrado Perro Adulto 8 kg')
        ->and($context['producto']['url'])->toBe($context['carrito']['url_restaurar']);

    $payload = reorderPayload($this, $context['carrito']['url_restaurar']);
    expect($payload['items'])->toBe([
        ['product_id' => '88', 'variation_id' => '880', 'qty' => 2],
        ['product_id' => '91', 'variation_id' => null, 'qty' => 3],
    ])->and($payload['mode'])->toBe('replace')->and($payload['site'])->toBe($this->site->publicId())
        ->and($payload['typ'])->toBe('cart'); // 0.67.0 (G12): el plugin solo acepta un token de carrito.
});

it('sin un pedido pagado no inventa carrito: la plantilla usa la tienda', function () {
    expect(TemplateContext::reorder($this->ws->id, $this->contact->id))->toBe([]);

    reorderPaidOrder($this, '2026-10-01 10:00:00', [['12', null, 'Cancelado', 1, 50000]], 'cancelled');
    expect(TemplateContext::reorder($this->ws->id, $this->contact->id))->toBe([]);

    // El pedido de otro espacio de trabajo nunca se mezcla.
    $other = $this->workspaceFor($this->owner);
    expect(TemplateContext::reorder($other->id, $this->contact->id))->toBe([]);
});
