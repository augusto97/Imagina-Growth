<?php

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LoyaltySettlement;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/LoyaltyFixtures.php';

/*
 * El saldo a favor a lo largo de la vida de un pedido (0.75.0): el cashback que se devuelve una sola vez, el saldo que no
 * se puede gastar dos veces cuando el pago falla o el pedido se cancela, y lo que el cupón rebajó de verdad.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    loyaltyFakeSite();
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => '100', 'coupons' => []])])]);
    $this->runWorker();
    $this->contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->firstOrFail());
});

/** Saldo de regalo y su cupón para un carrito; devuelve el código en minúsculas, como lo guarda WooCommerce. */
function walletCoupon($test, string $balance = '35000', string $cart = '282000.00'): string
{
    loyaltyIn($test->ws, fn ($ledger) => $ledger->creditWallet($test->contact->id, $balance, 'manual', 'gift'));

    return strtolower($test->signedJson('POST', '/v1/s/wallet/redeem', $test->site, $test->secret, ['customer_ref' => 'wc:77', 'cart_total' => $cart, 'currency' => 'COP', 'cart_token' => 'c_8f2a9d'])->assertOk()->json('coupon.code'));
}

/** Manda un evento del pedido 101 con su foto; cada llamada es un minuto más tarde. */
function walletOrder($test, string $event, string $status, string $code, array $props = [], array $order = []): void
{
    $test->minute = ($test->minute ?? 0) + 1;
    $at = now()->addMinutes($test->minute);
    $paid = in_array($status, ['processing', 'completed'], true);
    $test->postSigned($test->site, $test->secret, [$test->envelope($test->site, $event, $props + ($event === 'order.paid' || $event === 'order.created' ? [] : ['order_id' => '101']) + [
        'order' => $test->orderSnapshot(array_replace(['order_id' => '101', 'status' => $status, 'coupons' => [$code], 'paid_at' => $paid ? $at->toIso8601String() : null, 'modified_at' => $at->toIso8601String()], $order)),
    ], ['occurred_at' => $at->toIso8601String()])]);
    $test->runWorker();
}

function walletBalanceOf($test): string
{
    return loyaltyIn($test->ws, fn ($ledger) => $ledger->walletBalance($test->contact->id));
}

function walletCommands(string $command): int
{
    return Http::recorded()->filter(fn ($pair) => ($pair[0]->data()['command'] ?? null) === $command)->count();
}

it('la devolución quita el cashback una sola vez, también con parciales antes y avisos repetidos', function () {
    $program = loyaltyProgram($this->ws, ['wallet_rules' => ['cashback_pct' => '5']]);
    app(DatabaseLoyaltyLedger::class)->forgetProgram();
    $snapshot = fn (string $status, string $refunded, int $minute) => $this->orderSnapshot(['order_id' => '8000', 'status' => $status, 'coupons' => [], 'modified_at' => now()->addMinutes($minute)->toIso8601String(),
        'paid_at' => now()->toIso8601String(), 'totals' => ['subtotal' => '100000.00', 'discount' => '0.00', 'shipping' => '0.00', 'total' => '100000.00', 'refunded' => $refunded]]);
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $snapshot('processing', '0.00', 0)])]);
    $this->runWorker();
    $due = app(CurrentWorkspace::class)->run($this->ws, fn () => LoyaltySettlement::query()->firstOrFail()->due_at);
    $this->artisan('igr:loyalty:settle', ['--now' => $due->addMinute()->toIso8601String()])->assertSuccessful();
    // 5.000 de este pedido y 2.000 de regalo que nadie puede tocar.
    loyaltyIn($this->ws, fn ($ledger) => $ledger->creditWallet($this->contact->id, '2000', 'manual', 'gift-2'));
    expect(walletBalanceOf($this))->toBe('7000.00');

    $partial = $this->envelope($this->site, 'order.refunded', ['order_id' => '8000', 'refund_id' => '1', 'amount' => '40000.00', 'is_partial' => true, 'order' => $snapshot('processing', '40000.00', 1)]);
    $this->postSigned($this->site, $this->secret, [$partial]);
    $this->runWorker();
    expect(walletBalanceOf($this))->toBe('5000.00');

    // La total: el reembolso y el cambio de estado llegan juntos, y el reembolso se repite.
    $this->postSigned($this->site, $this->secret, [
        $this->envelope($this->site, 'order.refunded', ['order_id' => '8000', 'refund_id' => '2', 'amount' => '60000.00', 'is_partial' => false, 'order' => $snapshot('refunded', '100000.00', 2)]),
        $this->envelope($this->site, 'order.status_changed', ['order_id' => '8000', 'from' => 'processing', 'to' => 'refunded', 'order' => $snapshot('refunded', '100000.00', 2)]),
        $this->envelope($this->site, 'order.refunded', ['order_id' => '8000', 'refund_id' => '2', 'amount' => '60000.00', 'is_partial' => false]),
    ]);
    $this->runWorker();
    expect(walletBalanceOf($this))->toBe('2000.00')->and($program->exists)->toBeTrue();
});

it('un pago fallido no libera el saldo: lo libera la limpieza de las 24 horas', function () {
    $code = walletCoupon($this);
    walletOrder($this, 'order.created', 'pending', $code);
    walletOrder($this, 'order.failed', 'failed', $code);
    expect(walletBalanceOf($this))->toBe('0.00')->and(walletCommands('coupon.disable'))->toBe(0);

    // El segundo intento sí paga: el saldo se gastó una vez.
    walletOrder($this, 'order.paid', 'processing', $code);
    $this->travelTo(now()->addHours(30));
    $this->artisan('igr:loyalty:settle')->assertSuccessful();
    expect(walletBalanceOf($this))->toBe('0.00');
    $this->travelBack();
});

it('si nunca se paga, a las 24 horas apaga el cupón en la tienda y el saldo vuelve', function () {
    $code = walletCoupon($this);
    walletOrder($this, 'order.created', 'pending', $code);
    walletOrder($this, 'order.failed', 'failed', $code);
    $this->travelTo(now()->addHours(25));
    $this->artisan('igr:loyalty:settle')->assertSuccessful();
    expect(walletBalanceOf($this))->toBe('35000.00')->and(walletCommands('coupon.disable'))->toBe(1);
    $this->travelBack();
});

it('al cancelar apaga el cupón antes de devolver el saldo, y espera si la tienda no contesta', function () {
    $code = walletCoupon($this);
    walletOrder($this, 'order.created', 'on-hold', $code);
    loyaltySiteDown(true);
    walletOrder($this, 'order.cancelled', 'cancelled', $code);
    expect(walletBalanceOf($this))->toBe('0.00');

    loyaltySiteDown(false);
    walletOrder($this, 'order.status_changed', 'cancelled', $code, ['from' => 'on-hold', 'to' => 'cancelled']);
    expect(walletBalanceOf($this))->toBe('35000.00')
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => CouponIssued::query()->where('source_type', 'wallet')->value('status')))->toBe('expired');
});

it('si un pedido cancelado termina pagado, vuelve a descontar el saldo que usó', function () {
    $code = walletCoupon($this);
    walletOrder($this, 'order.created', 'pending', $code);
    walletOrder($this, 'order.cancelled', 'cancelled', $code);
    expect(walletBalanceOf($this))->toBe('35000.00');

    walletOrder($this, 'order.paid', 'processing', $code);
    walletOrder($this, 'order.status_changed', 'processing', $code, ['from' => 'cancelled', 'to' => 'processing']);
    expect(walletBalanceOf($this))->toBe('0.00');

    // Y si al final se cancela de verdad, vuelve una sola vez.
    walletOrder($this, 'order.cancelled', 'cancelled', $code);
    walletOrder($this, 'order.status_changed', 'cancelled', $code, ['from' => 'processing', 'to' => 'cancelled']);
    expect(walletBalanceOf($this))->toBe('35000.00');
});

it('si ese saldo ya se gastó, no queda en negativo y el equipo lo ve en el registro de actividad', function () {
    $code = walletCoupon($this);
    walletOrder($this, 'order.created', 'pending', $code);
    walletOrder($this, 'order.cancelled', 'cancelled', $code);
    loyaltyIn($this->ws, fn ($ledger) => $ledger->debitWallet($this->contact->id, '30000', 'manual', 'spent-elsewhere'));
    walletOrder($this, 'order.paid', 'processing', $code);
    expect(walletBalanceOf($this))->toBe('0.00');
    $log = DB::table('audit_logs')->where('action', 'loyalty.wallet_short')->get();
    expect($log)->toHaveCount(1)->and($log[0]->changes)->toContain('30000.00');
});

it('un aviso viejo de cancelación no devuelve el saldo de un pedido ya pagado', function () {
    $code = walletCoupon($this);
    walletOrder($this, 'order.paid', 'processing', $code);
    $old = now()->subHour()->toIso8601String();
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.failed', ['order_id' => '101', 'order' => $this->orderSnapshot(['order_id' => '101', 'status' => 'failed', 'coupons' => [$code], 'modified_at' => $old])], ['occurred_at' => $old])]);
    $this->runWorker();
    expect(walletBalanceOf($this))->toBe('0.00');
});

it('al pagarse cobra solo lo que el cupón rebajó y devuelve el resto', function () {
    // El cupón se pidió por 32.000 (con el envío) y los productos valían 20.000.
    $code = walletCoupon($this, '35000', '32000.00');
    expect(walletBalanceOf($this))->toBe('3000.00');
    walletOrder($this, 'order.paid', 'processing', $code, [], ['coupon_discounts' => [['code' => $code, 'amount' => '20000.00']]]);
    expect(walletBalanceOf($this))->toBe('15000.00');
    walletOrder($this, 'order.completed', 'completed', $code, [], ['coupon_discounts' => [['code' => $code, 'amount' => '20000.00']]]);
    expect(walletBalanceOf($this))->toBe('15000.00');

    // Al devolverlo del todo vuelve lo que se cobró, no lo que valía el cupón.
    walletOrder($this, 'order.refunded', 'refunded', $code, ['refund_id' => '5', 'amount' => '282000.00', 'is_partial' => false]);
    expect(walletBalanceOf($this))->toBe('35000.00');
});

it('la limpieza no se queda atascada con los cupones ya cerrados', function () {
    $code = walletCoupon($this);
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $rows = [];
        foreach (range(1, 510) as $i) {
            $id = strtoupper((string) Str::ulid());
            $base = ['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'kind' => 'wallet', 'currency' => 'COP', 'reason' => 'order', 'ref_type' => 'coupon', 'ref_id' => 'viejo'.$i, 'balance_after' => 0, 'created_at' => now()->subDays(3)];
            $rows[] = $base + ['id' => $id, 'delta' => -1, 'status' => 'pending', 'parent_id' => null, 'idempotency_key' => 'wallet-redeem:viejo'.$i];
            $rows[] = $base + ['id' => strtoupper((string) Str::ulid()), 'delta' => 1, 'status' => 'reversed', 'parent_id' => $id, 'idempotency_key' => 'settle:'.$id];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('loyalty_ledger')->insert($chunk);
        }
    });
    $this->travelTo(now()->addHours(25));
    $this->artisan('igr:loyalty:settle')->assertSuccessful();
    expect(walletBalanceOf($this))->toBe('35000.00')->and($code)->toStartWith('saldo-');
    $this->travelBack();
});

it('los cupones que esperan un pedido sin pagar no les quitan el turno a los demás', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $coupons = $ledger = $orders = [];
        foreach (range(1, 505) as $i) {
            $id = strtoupper((string) Str::ulid());
            $at = now()->subDays(3);
            $coupons[] = ['id' => $id, 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'code' => 'SALDO-VIEJO'.$i, 'contact_id' => $this->contact->id, 'source_type' => 'wallet', 'kind' => 'fixed_cart', 'amount' => 1, 'status' => 'active', 'expires_at' => $at->addDay(), 'created_at' => $at, 'updated_at' => $at];
            $ledger[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'kind' => 'wallet', 'currency' => 'COP', 'reason' => 'order', 'ref_type' => 'coupon', 'ref_id' => $id, 'balance_after' => 0, 'created_at' => $at, 'delta' => -1, 'status' => 'pending', 'idempotency_key' => 'wallet-redeem:'.$id];
            $orders[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => 'v'.$i, 'contact_id' => $this->contact->id, 'status' => 'on-hold', 'is_paid' => false, 'currency' => 'COP', 'total' => 1, 'total_ws' => 1, 'coupon_codes' => json_encode(['saldo-viejo'.$i]), 'created_at' => $at, 'updated_at' => $at];
        }
        foreach (['coupons_issued' => $coupons, 'loyalty_ledger' => $ledger, 'orders' => $orders] as $table => $rows) {
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    });
    $this->travelTo(now()->addSecond());
    $code = walletCoupon($this);
    $this->travelTo(now()->addHours(25));
    $this->artisan('igr:loyalty:settle')->assertSuccessful();
    $status = app(CurrentWorkspace::class)->run($this->ws, fn () => CouponIssued::query()->where('code', strtoupper($code))->value('status'));
    expect($status)->toBe('expired')->and(walletCommands('coupon.disable'))->toBe(1);
    $this->travelBack();
});
