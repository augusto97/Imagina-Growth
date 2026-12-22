<?php

use App\Analytics\Ch;
use App\Domain\Loyalty\Actions\EvaluateTier;
use App\Domain\Onsite\Queries\WidgetStats;
use App\Domain\Sites\Models\Site;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Resultados (0.76.0): los filtros de dispositivo y ciudad también valen para los pedidos, el mismo número de producto en
 * dos tiendas no se junta y los descuentos, envíos, costos y ventas por producto salen en la moneda del negocio.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    config(['igr.analytics.cache' => false]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Tienda Caracas', 'USD');
    [$this->site] = $this->connectedSite($this->ws, 'caracas.com');
    $this->get2 = fn (string $path) => $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/analytics/{$path}")->assertOk()->json();
    $this->n = 0;
    /** Un pedido pagado hace dos días con sus productos ([id, nombre, cantidad, total del renglón, costo]). */
    $this->order = function (Site $site, array $cols, array $items = []) {
        $id = strtoupper((string) Str::ulid());
        $at = now()->subDays(2)->format('Y-m-d H:i:s');
        DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'external_id' => (string) ++$this->n,
            'status' => 'completed', 'is_paid' => true, 'paid_at' => $at, 'currency' => 'USD', 'total' => 100, 'total_ws' => 100, 'net_ws' => 100,
            'created_at' => $at, 'updated_at' => $at]);
        foreach ($items as [$pid, $name, $qty, $total, $cost]) {
            DB::table('order_items')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $site->workspace_id, 'order_id' => $id, 'external_product_id' => $pid,
                'name' => $name, 'category_ids' => '[]', 'qty' => $qty, 'unit_price' => $total / $qty, 'line_total' => $total, 'cost' => $cost]);
        }

        return $id;
    };
    $this->sessions = function (Site $site, string $city, string $device, int $n) {
        app(Ch::class)->insert('sessions', array_map(fn (int $i) => [
            'workspace_id' => $this->ws->ch_id, 'site_id' => $site->ch_id, 'session_id' => (string) Str::uuid(), 'anonymous_id' => 'a'.$i, 'contact_id' => '',
            'started_at' => now()->subDays(2)->format('Y-m-d H:i:s.v'), 'ended_at' => now()->subDays(2)->addMinutes(5)->format('Y-m-d H:i:s.v'),
            'pageviews' => 3, 'channel' => 'direct', 'device_type' => $device, 'city' => $city, 'purchased' => 0, 'revenue' => '0',
        ], range(1, $n)));
    };
});

it('el dispositivo filtra también los pedidos y dice cuántos no lo traen', function () {
    ($this->order)($this->site, ['total_ws' => 70, 'wc_attribution' => json_encode(['source_type' => 'utm', 'device_type' => 'Mobile'])]);
    ($this->order)($this->site, ['total_ws' => 20, 'wc_attribution' => json_encode(['device_type' => 'Desktop'])]);
    ($this->order)($this->site, ['total_ws' => 5, 'wc_attribution' => json_encode(['source_type' => 'admin'])]);
    ($this->order)($this->site, ['total_ws' => 3]);
    ($this->sessions)($this->site, 'Caracas', 'mobile', 4);

    $all = ($this->get2)('overview');
    $mobile = ($this->get2)('overview?device=mobile');
    expect($all['data']['kpis'])->toMatchArray(['orders' => 4])->and($all['orders_without_device'])->toBe(0)
        ->and($mobile['data']['kpis'])->toMatchArray(['orders' => 1])
        ->and((float) $mobile['data']['kpis']['revenue'])->toBe(70.0)
        ->and($mobile['orders_without_device'])->toBe(2)
        ->and((float) ($this->get2)('overview?device=tablet')['data']['kpis']['revenue'])->toBe(0.0);

    $byDevice = collect(($this->get2)('query?metrics=orders,sessions,users&dimensions=device')['rows'])->keyBy('device');
    expect($byDevice['mobile'])->toMatchArray(['orders' => 1, 'sessions' => 4])->and($byDevice['desktop']['orders'])->toBe(1)->and($byDevice['']['orders'])->toBe(2);
});

it('la ciudad se elige de la lista con pedidos y no distingue tildes, mayúsculas ni «D.C.»', function () {
    foreach (['Bogotá D.C.', 'Bogotá D.C.', 'bogota', 'BOGOTÁ', 'Medellín', ''] as $city) {
        ($this->order)($this->site, ['shipping_city' => $city]);
    }
    ($this->sessions)($this->site, 'Bogota', 'mobile', 3);
    ($this->sessions)($this->site, 'Medellin', 'mobile', 2);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra');
    ($this->order)($this->connectedSite($other, 'otra.com')[0], ['shipping_city' => 'Lima']);

    expect(($this->get2)('cities')['data'])->toBe([['city' => 'Bogotá D.C.', 'orders' => 4], ['city' => 'Medellín', 'orders' => 1]])
        ->and(($this->get2)('cities?search=MEDELLIN')['data'])->toBe([['city' => 'Medellín', 'orders' => 1]])
        ->and(($this->get2)('cities?search=lima')['data'])->toBe([]);

    foreach (['Bogotá D.C.', 'bogota'] as $city) {
        expect(($this->get2)('query?metrics=orders,sessions&'.http_build_query(['city' => $city]))['totals'])->toBe(['orders' => 4, 'sessions' => 3]);
    }
    $this->actingAs($this->owner)->getJson("/api/w/{$other->publicId()}/analytics/cities")->assertNotFound();
});

it('el mismo número de producto en dos tiendas son dos productos, cada uno con su tienda', function () {
    [$second] = $this->connectedSite($this->ws, 'valencia.com');
    for ($i = 0; $i < 5; $i++) {
        $contacts[$i] = strtoupper((string) Str::ulid());
        DB::table('contacts')->insert(['id' => $contacts[$i], 'workspace_id' => $this->ws->id, 'revenue_total_ws' => 100, 'orders_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
        ($this->order)($this->site, ['contact_id' => $contacts[$i], 'is_first_order' => true], [['88', 'Pintura azul', 1, 60, 30], ['90', 'Rodillo', 1, 40, 10]]);
    }
    ($this->order)($second, ['total' => 9, 'total_ws' => 9], [['88', 'Camisa', 1, 9, 4]]);
    foreach ([[$this->site, 200], [$second, 3]] as [$site, $stock]) {
        DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => '88', 'type' => 'simple', 'status' => 'publish', 'content_hash' => 'x',
            'name' => $site->host, 'category_ids' => '[]', 'stock_qty' => $stock, 'created_at' => now(), 'updated_at' => now()]);
        app(Ch::class)->insert('events', array_map(fn () => ['workspace_id' => $this->ws->ch_id, 'site_id' => DB::table('sites')->where('id', $site->id)->value('ch_id'), 'event_id' => (string) Str::uuid7(), 'event' => 'product.viewed',
            'occurred_at' => now()->subDay()->format('Y-m-d H:i:s.v'), 'received_at' => now()->format('Y-m-d H:i:s.v'), 'product_id' => '88'], range(1, $stock)));
    }

    $data = ($this->get2)('products')['data'];
    $rows = collect($data['products'])->keyBy(fn ($p) => $p['store'].':'.$p['product_id']);
    expect($rows)->toHaveCount(3)
        ->and($rows['caracas.com:88'])->toMatchArray(['name' => 'Pintura azul', 'orders' => 5, 'revenue' => 300, 'views' => 200, 'stock_qty' => 200])
        ->and($rows['valencia.com:88'])->toMatchArray(['name' => 'Camisa', 'orders' => 1, 'revenue' => 9, 'views' => 3, 'stock_qty' => 3, 'days_of_stock' => 90])
        ->and(collect($data['entry_products'])->pluck('store', 'name')->all())->toEqual(['Pintura azul' => 'caracas.com', 'Rodillo' => 'caracas.com'])
        // El par solo existe en la primera tienda, y se mide con la Pintura azul (5), sin sumarle la Camisa.
        ->and($data['bought_together'][0])->toMatchArray(['store' => 'caracas.com', 'orders' => 5, 'confidence' => 1]);

    $profit = collect(($this->get2)('profitability')['data']['products'] ?? [])->keyBy('name');
    expect($profit)->toBeEmpty(); // sin costo por pedido no hay rentabilidad que mostrar
    DB::table('orders')->update(['cost_ws' => 40]);
    $profit = collect(($this->get2)('profitability')['data']['products'])->keyBy('name');
    expect($profit['Pintura azul'])->toMatchArray(['store' => 'caracas.com', 'revenue' => 300, 'cost' => 150])->and($profit['Camisa'])->toMatchArray(['store' => 'valencia.com', 'revenue' => 9, 'cost' => 4]);

    // Con una sola tienda no hace falta decir cuál.
    DB::table('order_items')->delete();
    DB::table('orders')->delete();
    DB::table('products')->delete();
    DB::table('sites')->where('id', $second->id)->delete();
    ($this->order)($this->site, [], [['88', 'Pintura azul', 1, 60, 30]]);
    expect(($this->get2)('products')['data']['products'][0]['store'])->toBeNull();
});

it('descuentos, envíos, impuestos, reembolsos, costos y ventas por producto van en la moneda del negocio', function () {
    ExchangeRates::store('2026-01-01', ['VES' => 500.0], 'prueba');
    $ves = ['currency' => 'VES', 'total' => 50000, 'total_ws' => 100, 'net_ws' => 80, 'cost_ws' => 30, 'discount' => 5000, 'shipping' => 7500, 'tax' => 2500, 'refunded' => 10000, 'coupon_codes' => '["BIENVENIDA"]'];
    ($this->order)($this->site, $ves, [['88', 'Pintura', 2, 40000, 7500]]);
    ($this->order)($this->site, ['total' => 20, 'total_ws' => 20, 'net_ws' => 20, 'cost_ws' => 5, 'discount' => 2, 'coupon_codes' => '["BIENVENIDA"]'], [['88', 'Pintura', 1, 20, 5]]);
    // Sin tasa ese día: no suma en ninguna cifra hasta tenerla, igual que en las ventas.
    ($this->order)($this->site, ['total_ws' => null, 'net_ws' => null, 'cost_ws' => null] + $ves, [['88', 'Pintura', 1, 40000, 7500]]);
    // Con un cupón del 100 % no hay tasa que sacar del total: solo cuenta si ya está en la moneda del negocio.
    ($this->order)($this->site, ['total' => 0, 'total_ws' => 0, 'net_ws' => 0, 'discount' => 7, 'coupon_codes' => '["REGALO"]']);
    ($this->order)($this->site, ['currency' => 'VES', 'total' => 0, 'total_ws' => 0, 'net_ws' => 0, 'discount' => 90000, 'coupon_codes' => '["REGALO"]']);

    $coupons = ($this->get2)('coupons')['data'];
    expect((float) $coupons['discount'])->toBe(19.0)
        ->and(collect($coupons['codes'])->pluck('discount', 'code')->map(fn ($d) => (float) $d)->all())->toEqual(['BIENVENIDA' => 12.0, 'REGALO' => 7.0])
        ->and((float) collect($coupons['trend'])->sum('discount'))->toBe(19.0)
        ->and((float) ($this->get2)('products')['data']['products'][0]['revenue'])->toBe(100.0);

    $totals = ($this->get2)('query?metrics=refunded,discount')['totals'];
    expect((float) $totals['refunded'])->toBe(20.0)->and((float) $totals['discount'])->toBe(19.0);

    $profit = ($this->get2)('profitability')['data'];
    // Ventas 120 − envío 15 − impuestos 5 − costo 35.
    expect((float) $profit['gross_margin'])->toBe(65.0)
        ->and($profit['products'][0])->toMatchArray(['revenue' => 100, 'cost' => 35, 'margin' => 65]);
});

it('un pedido sin tasa todavía no cuenta como si fuera de la moneda del negocio en el VIP, los formularios ni los puntos', function () {
    $contact = strtoupper((string) Str::ulid());
    DB::table('contacts')->insert(['id' => $contact, 'workspace_id' => $this->ws->id, 'created_at' => now(), 'updated_at' => now()]);
    $of = ['contact_id' => $contact, 'attributed_widget_id' => 'W1'];
    // 90.000 bolívares sin tasa y 50.000 que valen 100 dólares, con la mitad devuelta.
    ($this->order)($this->site, $of + ['currency' => 'VES', 'total' => 90000, 'total_ws' => null]);
    ($this->order)($this->site, $of + ['currency' => 'VES', 'total' => 50000, 'total_ws' => 100, 'refunded' => 25000]);

    app(CurrentWorkspace::class)->run($this->ws, function () use ($contact) {
        expect(EvaluateTier::metrics($contact)['spend_12m'])->toBe(50.0)
            ->and((float) (new WidgetStats)->summary($this->ws, ['W1'], CarbonImmutable::now()->subDays(30), CarbonImmutable::now())['W1']['revenue'])->toBe(50.0);
    });
});
