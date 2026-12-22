<?php

use App\Domain\Commerce\Actions\FillMissingRates;
use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Projectors\FxConverter;
use App\Domain\Contacts\Models\Contact;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Pedidos y carritos en otra moneda (0.75.0): se guardan solo tasas desde el dólar, así que la inversa (bolívares a
 * dólares) y el cruce (pesos mexicanos a colombianos) salen de ellas. Sin tasa a esa fecha no se inventa ninguna, y lo
 * que quedó sin convertir se completa solo.
 */

function fxRun($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

it('convierte con la tasa directa, la inversa y el cruce por el dólar, con la del día o la última anterior', function () {
    ExchangeRates::store('2026-11-10', ['COP' => 4000.0, 'MXN' => 20.0, 'VES' => 800.0], 'prueba');
    ExchangeRates::store('2026-11-20', ['COP' => 4400.0, 'VES' => 1000.0], 'prueba');
    $fx = new FxConverter(new ExchangeRates);
    $on = fn (string $day) => CarbonImmutable::parse($day, 'UTC');

    expect((float) $fx->rate('USD', 'COP', $on('2026-11-12')))->toBe(4000.0)
        ->and((float) $fx->rate('VES', 'USD', $on('2026-11-19')))->toBe(0.00125)
        ->and((float) $fx->rate('VES', 'USD', $on('2026-11-25')))->toBe(0.001)
        ->and((float) $fx->rate('MXN', 'COP', $on('2026-11-21')))->toBe(220.0)
        ->and($fx->rate('cop', 'COP', $on('2020-01-01')))->toBe('1')
        // Antes de la primera tasa no se usa una posterior: en bolívares sería otra cifra.
        ->and($fx->rate('VES', 'USD', $on('2026-11-09')))->toBeNull()
        ->and($fx->rate('PEN', 'USD', $on('2026-11-25')))->toBeNull();
});

it('un pedido en bolívares suma en dólares en las ventas y en el cliente', function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Tienda Caracas', 'USD');
    [$site, $secret] = $this->connectedSite($this->ws);
    ExchangeRates::store('2026-01-01', ['VES' => 500.0], 'prueba');
    $order = $this->orderSnapshot(['order_id' => '1', 'currency' => 'VES', 'coupons' => []]);
    $order['totals'] = array_replace($order['totals'], ['total' => '50000.00', 'shipping' => '5000.00', 'tax' => '0', 'refunded' => '0']);

    $this->postSigned($site, $secret, [
        $this->envelope($site, 'order.paid', ['order' => $order]),
        $this->envelope($site, 'cart.updated', ['cart_token' => 'c_token_ves', 'items' => [['product_id' => '88', 'qty' => 1, 'price' => '50000.00']], 'subtotal' => '50000.00', 'coupons' => [], 'currency' => 'VES'], ['schema_version' => 3, 'identity' => ['anonymous_id' => 'otra-persona']]),
    ]);
    $this->runWorker();

    fxRun($this, function () {
        $saved = Order::query()->sole();
        expect($saved->total_ws)->toBe('100.00')->and($saved->getAttribute('net_ws'))->toBe('90.00')
            ->and(Cart::query()->where('token', 'c_token_ves')->sole()->subtotal_ws)->toBe('100.00');
    });
});

describe('lo que quedó sin tasa', function () {
    beforeEach(function () {
        $this->ws = $this->workspaceFor($this->userWith2fa(), 'Tienda Caracas', 'USD');
        $this->contact = fxRun($this, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana']));
        $order = function (string $ext, array $cols) {
            $id = strtoupper((string) Str::ulid());
            DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $this->ws->id, 'site_id' => 'S1', 'external_id' => $ext, 'contact_id' => $this->contact->id,
                'status' => 'completed', 'is_paid' => true, 'paid_at' => '2026-12-10 12:00:00', 'currency' => 'VES', 'total' => 90000, 'shipping' => 9000,
                'created_at' => '2026-12-10 12:00:00', 'updated_at' => '2026-12-11 08:00:00.123']);

            return $id;
        };
        $this->empty = $order('1', []);
        $this->zero = $order('2', ['total_ws' => 0, 'net_ws' => 0]);
        $this->old = $order('3', ['paid_at' => '2026-10-01 12:00:00', 'created_at' => '2026-10-01 12:00:00']);
        $this->own = $order('4', ['currency' => 'USD', 'total' => 20, 'total_ws' => 20, 'net_ws' => 20]);
        DB::table('order_items')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'order_id' => $this->empty,
            'external_product_id' => '88', 'name' => 'Pintura', 'category_ids' => '[]', 'qty' => 2, 'unit_price' => 45000, 'line_total' => 90000, 'cost' => 9000]);
        $cart = fn (string $token, string $currency, float $subtotal, float $ws) => DB::table('carts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id,
            'site_id' => 'S1', 'token' => $token, 'status' => 'abandoned', 'currency' => $currency, 'subtotal' => $subtotal, 'subtotal_ws' => $ws,
            'last_activity_at' => $token === 'viejo' ? '2026-10-01 12:00:00' : '2026-12-10 12:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $cart('malo', 'VES', 45000, 45000);
        $cart('viejo', 'VES', 45000, 45000);
        $cart('bueno', 'USD', 30, 30);
        ExchangeRates::store('2026-12-01', ['VES' => 900.0], 'prueba');
    });

    it('el comando de cada noche convierte los pedidos y carritos en cero, y repetirlo no cambia nada', function () {
        $this->artisan('igr:fx:fill-missing')->expectsOutputToContain('2 pedidos y 2 carritos convertidos; 1 pedidos siguen sin tasa')->assertSuccessful();

        $row = fn (string $id) => DB::table('orders')->where('id', $id)->first();
        expect($row($this->empty)->total_ws)->toBe('100.00')->and($row($this->empty)->net_ws)->toBe('90.00')->and($row($this->empty)->cost_ws)->toBe('20.00')
            ->and($row($this->empty)->updated_at)->toBe('2026-12-11 08:00:00.123')
            ->and($row($this->zero)->total_ws)->toBe('100.00')->and($row($this->zero)->cost_ws)->toBeNull()
            // El de antes de la primera tasa sigue vacío: no se inventa.
            ->and($row($this->old)->total_ws)->toBeNull()
            ->and($row($this->own)->total_ws)->toBe('20.00')
            ->and(DB::table('carts')->pluck('subtotal_ws', 'token')->all())->toEqual(['malo' => '50.00', 'viejo' => '0.00', 'bueno' => '30.00'])
            // Los totales del cliente se rehacen: 100 + 100 + 20 (el que sigue sin tasa no suma).
            ->and((string) fxRun($this, fn () => Contact::query()->findOrFail($this->contact->id)->getAttribute('revenue_total_ws')))->toBe('220.00');

        expect(fxRun($this, fn () => app(FillMissingRates::class)->handle($this->ws, 1)))->toBe(['orders' => 0, 'carts' => 0, 'missing' => 1]);
    });

    it('una tasa fijada a mano desde una fecha anterior completa los que faltaban', function () {
        DB::table('fx_rate_overrides')->insert(['currency' => 'VES', 'rate' => 450, 'effective_from' => '2026-09-01', 'created_at' => now(), 'updated_at' => now()]);

        expect(fxRun($this, fn () => app(FillMissingRates::class)->handle($this->ws)))->toBe(['orders' => 3, 'carts' => 2, 'missing' => 0])
            ->and(DB::table('orders')->where('id', $this->old)->value('total_ws'))->toBe('200.00');
    });

    it('no toca los pedidos de otro negocio', function () {
        $other = $this->workspaceFor($this->userWith2fa(), 'Otra', 'USD');
        DB::table('orders')->where('id', $this->empty)->update(['workspace_id' => $other->id]);

        fxRun($this, fn () => app(FillMissingRates::class)->handle($this->ws));
        expect(DB::table('orders')->where('id', $this->empty)->value('total_ws'))->toBeNull();
    });
});
