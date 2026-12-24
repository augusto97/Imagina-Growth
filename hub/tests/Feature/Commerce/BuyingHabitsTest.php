<?php

use App\Domain\Commerce\Coupons\BuyingHabits;
use App\Domain\Commerce\Coupons\NeedRule;
use App\Domain\Contacts\Models\Contact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Quién compra sin descuento y quién necesita el empujón (0.94.0, docs/diseno/reglas-y-ritmo.md §6): la regla que usan la revisión de una
 * campaña, el envío y el paso «Dar un cupón».
 */

uses(CampaignFixtures::class);

/** Un pedido pagado hace tantos días; con `$unit` lleva un renglón del producto dado a ese precio. */
function habitsOrder(object $test, Contact $contact, int $daysAgo, array $attrs = [], ?string $product = null, float $unit = 0): string
{
    $id = strtoupper((string) Str::ulid());
    $at = now()->subDays($daysAgo)->subMinutes(5);
    DB::table('orders')->insert($attrs + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => 'S1', 'external_id' => $id, 'contact_id' => $contact->id, 'status' => 'completed',
        'is_paid' => true, 'paid_at' => $at, 'currency' => 'COP', 'subtotal' => 100000, 'discount' => 0, 'shipping' => 10000, 'total' => 110000, 'total_ws' => 110000, 'refunded' => 0,
        'coupon_codes' => '[]', 'created_at' => $at, 'updated_at' => $at]);
    if ($product !== null) {
        DB::table('order_items')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'order_id' => $id, 'product_id' => $product, 'external_product_id' => '1',
            'name' => 'Pintura', 'qty' => 1, 'unit_price' => $unit, 'line_total' => $unit]);
    }

    return $id;
}

function habitsProduct(object $test, float $regular, ?float $sale): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('products')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => 'S1', 'external_id' => $id, 'type' => 'simple', 'name' => 'Pintura', 'price' => $sale ?? $regular,
        'regular_price' => $regular, 'sale_price' => $sale, 'status' => 'publish', 'content_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** Por qué lleva el cupón cada persona, con la regla dada. */
function habitsReason(object $test, Contact $contact, ?NeedRule $rule = null, ?CarbonImmutable $asOf = null): string
{
    return ($rule ?? new NeedRule)->reason(BuyingHabits::one($test->ws->id, $contact->id, $asOf));
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23 09:00:00', 'America/Bogota'));
    $this->campaignWorkspace();
    $this->ws->forceFill(['currency' => 'COP'])->save();
});

it('compra sin descuento quien pagó completas la mayoría de sus compras y no se está yendo', function () {
    [$full, $mostly, $half, $coupons, $new, $once, $away] = array_map(fn (string $n) => $this->contact($n), ['Ana', 'Beto', 'Caro', 'Dana', 'Eva', 'Fabio', 'Gil']);
    foreach ([10, 60, 100] as $d) {
        habitsOrder($this, $full, $d);
        habitsOrder($this, $mostly, $d, $d === 100 ? ['discount' => 10000, 'coupon_codes' => '["HOLA"]'] : []);
        habitsOrder($this, $coupons, $d, ['discount' => 10000, 'coupon_codes' => '["HOLA"]']);
        habitsOrder($this, $away, $d + 200);
    }
    habitsOrder($this, $half, 10);
    habitsOrder($this, $half, 20, ['coupon_codes' => '["ENVIO"]']); // un cupón de envío gratis no descuenta de los productos, pero es un cupón
    habitsOrder($this, $once, 10);

    expect(habitsReason($this, $full))->toBe(NeedRule::FULL_PRICE)
        ->and(habitsReason($this, $mostly))->toBe(NeedRule::FULL_PRICE)
        ->and(habitsReason($this, $half))->toBe(NeedRule::DISCOUNT) // la mitad no es la mayoría
        ->and(habitsReason($this, $coupons))->toBe(NeedRule::DISCOUNT)
        ->and(habitsReason($this, $new))->toBe(NeedRule::NEVER)
        ->and(habitsReason($this, $once))->toBe(NeedRule::UNKNOWN)
        ->and(habitsReason($this, $away))->toBe(NeedRule::LEAVING);
    // La regla se puede cambiar: más exigente, con una sola compra o con más tiempo.
    expect(habitsReason($this, $mostly, new NeedRule(share: 80)))->toBe(NeedRule::DISCOUNT)
        ->and(habitsReason($this, $full, new NeedRule(share: 100)))->toBe(NeedRule::FULL_PRICE)
        ->and(habitsReason($this, $once, new NeedRule(minOrders: 1)))->toBe(NeedRule::FULL_PRICE)
        ->and(habitsReason($this, $away, new NeedRule(days: 365)))->toBe(NeedRule::FULL_PRICE);
});

it('los pedidos cancelados, devueltos, sin pagar o de después de ese momento no cuentan', function () {
    $ana = $this->contact('Ana');
    habitsOrder($this, $ana, 10);
    habitsOrder($this, $ana, 5, ['status' => 'cancelled']);
    habitsOrder($this, $ana, 5, ['status' => 'refunded']);
    habitsOrder($this, $ana, 5, ['refunded' => 110000]);
    habitsOrder($this, $ana, 5, ['is_paid' => false, 'status' => 'pending']);
    habitsOrder($this, $ana, 5, ['total' => 0, 'total_ws' => 0, 'subtotal' => 0]); // una muestra gratis
    expect(BuyingHabits::one($this->ws->id, $ana->id))->toMatchObject(['known' => 1, 'full' => 1, 'days' => 10])
        ->and(BuyingHabits::one($this->ws->id, $ana->id, now()->subDays(20)->toImmutable()))->toBeNull();
    // Con una devolución de solo una parte, la compra sigue siendo una compra.
    habitsOrder($this, $ana, 3, ['refunded' => 20000]);
    expect(BuyingHabits::one($this->ws->id, $ana->id))->toMatchObject(['known' => 2, 'full' => 2, 'days' => 3]);
});

it('con todo en promoción nadie compra sin descuento, también si los precios llevan impuestos', function () {
    [$sale, $regular] = [$this->contact('Ana'), $this->contact('Beto')];
    $product = habitsProduct($this, 140000, 119000);
    foreach ([10, 40] as $d) {
        // 119.000 con el 19 % de impuesto son 100.000 en el renglón; 140.000, 117.647.
        habitsOrder($this, $sale, $d, ['subtotal' => 100000, 'shipping' => 0, 'tax' => 19000, 'total' => 119000, 'total_ws' => 119000], $product, 100000);
        habitsOrder($this, $regular, $d, ['subtotal' => 117647, 'shipping' => 0, 'tax' => 22353, 'total' => 140000, 'total_ws' => 140000], $product, 117647);
    }
    expect(habitsReason($this, $sale))->toBe(NeedRule::DISCOUNT)->and(habitsReason($this, $regular))->toBe(NeedRule::FULL_PRICE);
    // Un producto que no está en oferta no dice nada raro.
    $caro = $this->contact('Caro');
    foreach ([10, 40] as $d) {
        habitsOrder($this, $caro, $d, [], habitsProduct($this, 100000, null), 100000);
    }
    expect(habitsReason($this, $caro))->toBe(NeedRule::FULL_PRICE);
});

it('lo que suele valer su compra es lo que paga completo, en la moneda del negocio y sin el envío', function () {
    $ana = $this->contact('Ana');
    habitsOrder($this, $ana, 10, ['subtotal' => 100000, 'shipping' => 8000, 'total' => 108000, 'total_ws' => 108000]);
    habitsOrder($this, $ana, 20, ['subtotal' => 300000, 'shipping' => 12000, 'total' => 312000, 'total_ws' => 312000]);
    habitsOrder($this, $ana, 30, ['subtotal' => 900000, 'discount' => 90000, 'coupon_codes' => '["X"]', 'total' => 820000, 'total_ws' => 820000]);
    expect(BuyingHabits::one($this->ws->id, $ana->id))->toMatchObject(['known' => 3, 'full' => 2, 'ticket' => 200000.0, 'shipping' => 10000.0]);
    // En dólares, con la tasa que ya se usó para ese pedido.
    $beto = $this->contact('Beto');
    habitsOrder($this, $beto, 10, ['currency' => 'USD', 'subtotal' => 50, 'shipping' => 0, 'total' => 50, 'total_ws' => 200000]);
    expect(BuyingHabits::one($this->ws->id, $beto->id)?->ticket)->toEqualWithDelta(200000.0, 0.01);
});

it('en servicios cuentan las cotizaciones pagadas y las citas; lo que no dice si hubo descuento solo dice que es cliente', function () {
    [$quoted, $discounted, $booked, $linked] = array_map(fn (string $n) => $this->contact($n), ['Ana', 'Beto', 'Caro', 'Dana']);
    $n = 0;
    $id = fn (): string => strtoupper((string) Str::ulid());
    $quote = function (Contact $c, float $saved) use ($id, &$n): void {
        $quote = $id();
        DB::table('sales_quotes')->insert(['id' => $quote, 'workspace_id' => $this->ws->id, 'number' => ++$n, 'title' => 'Obra', 'contact_id' => $c->id, 'created_via' => 'contact', 'status' => 'accepted', 'currency' => 'COP',
            'subtotal' => 500000, 'saved' => $saved, 'total' => 500000 - $saved, 'accepted_at' => now()->subDays(12), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([12, 2] as $d) { // el anticipo y el saldo: una sola compra
            DB::table('payment_links')->insert(['id' => $id(), 'workspace_id' => $this->ws->id, 'payment_account_id' => $id(), 'provider' => 'wompi', 'contact_id' => $c->id, 'kind' => 'manual', 'concept' => 'Obra', 'amount' => 250000, 'currency' => 'COP',
                'status' => 'paid', 'paid_at' => now()->subDays($d), 'counts_in' => 'charge', 'sales_quote_id' => $quote, 'created_via' => 'panel', 'created_at' => now(), 'updated_at' => now()]);
        }
    };
    $quote($quoted, 0);
    $quote($quoted, 0);
    $quote($discounted, 50000);
    foreach ([[$booked, 'paid', 'completed', 20], [$booked, 'paid', 'booked', -3], [$booked, 'paid', 'cancelled', 5], [$linked, null, 'completed', 30]] as [$c, $payment, $status, $d]) {
        DB::table('appointments')->insert(['id' => $id(), 'workspace_id' => $this->ws->id, 'contact_id' => $c->id, 'service_id' => $id(), 'starts_at' => now()->subDays($d), 'ends_at' => now()->subDays($d)->addHour(), 'status' => $status,
            'channel' => 'page', 'manage_token' => 'x', 'manage_token_hash' => hash('sha256', $id()), 'payment_status' => $payment, 'price' => 80000, 'currency' => 'COP', 'created_at' => now()->subDays(max($d, 1)), 'updated_at' => now()]);
    }
    DB::table('payment_links')->insert(['id' => $id(), 'workspace_id' => $this->ws->id, 'payment_account_id' => $id(), 'provider' => 'wompi', 'contact_id' => $linked->id, 'kind' => 'manual', 'concept' => 'Abono', 'amount' => 90000, 'currency' => 'COP',
        'status' => 'paid', 'paid_at' => now()->subDays(4), 'counts_in' => 'charge', 'created_via' => 'panel', 'created_at' => now(), 'updated_at' => now()]);

    expect(BuyingHabits::one($this->ws->id, $quoted->id))->toMatchObject(['known' => 2, 'full' => 2, 'days' => 12, 'ticket' => 500000.0])
        ->and(habitsReason($this, $quoted))->toBe(NeedRule::FULL_PRICE)
        ->and(habitsReason($this, $discounted))->toBe(NeedRule::DISCOUNT)
        ->and(BuyingHabits::one($this->ws->id, $booked->id))->toMatchObject(['known' => 2, 'full' => 2, 'days' => 0, 'ticket' => 80000.0])
        ->and(BuyingHabits::one($this->ws->id, $linked->id))->toMatchObject(['known' => 0, 'full' => 0, 'days' => 4])
        ->and(habitsReason($this, $linked))->toBe(NeedRule::UNKNOWN);
});

it('«se está yendo» es el doble de lo que suelen tardar los clientes de ese negocio', function () {
    expect(NeedRule::forWorkspace($this->ws->id)->toArray())->toBe(['share' => 50, 'min_orders' => 2, 'days' => 180]);
    foreach ([14, 15, 16] as $i => $gap) {
        $this->contact('Cliente '.$i, [], ['avg_days_between_orders' => $gap]);
    }
    Cache::forget("ws:{$this->ws->id}:commerce:usual-days"); // se recalcula cada hora
    expect(NeedRule::forWorkspace($this->ws->id)->days)->toBe(30)
        ->and(NeedRule::from(['share' => 80, 'days' => 77], $this->ws->id)->toArray())->toBe(['share' => 80, 'min_orders' => 2, 'days' => 30]);
});
