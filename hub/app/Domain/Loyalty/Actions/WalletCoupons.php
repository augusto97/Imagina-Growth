<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Models\Order;
use App\Domain\Loyalty\Jobs\ReleaseWalletCoupon;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;

/**
 * El saldo que un pedido usó por sus cupones «SALDO-…» (0.75.0). Todo se calcula contra lo que el libro ya tiene cobrado
 * por ese cupón, así que un aviso repetido o que llega tarde no cobra ni devuelve dos veces:
 *
 * - `confirm()` (pedido pagado): cobra lo que el cupón rebajó de verdad y devuelve lo que sobró. Si el saldo ya se había
 *   liberado (el pago falló o el pedido se canceló antes), lo vuelve a descontar.
 * - `giveBack()` (cancelado o devuelto del todo): devuelve lo cobrado y apaga el cupón en la tienda; si el saldo seguía
 *   reservado, se libera después de apagarlo.
 */
final class WalletCoupons
{
    public function __construct(
        private readonly DatabaseLoyaltyLedger $ledger,
        private readonly CurrentWorkspace $current,
        private readonly RecordAuditLog $audit,
    ) {}

    /** @return list<CouponIssued> los cupones de saldo que usó el pedido */
    public function of(Order $order): array
    {
        $codes = array_values(array_filter(array_map(fn ($c) => strtoupper((string) $c), (array) ($order->coupon_codes ?? []))));
        if ($codes === []) {
            return [];
        }

        return array_values(CouponIssued::query()->where('site_id', $order->site_id)->where('source_type', 'wallet')->whereIn('code', $codes)->get()->all());
    }

    public function confirm(CouponIssued $coupon, Order $order): void
    {
        $debit = self::debit($coupon);
        if ($debit === null) {
            return;
        }
        $used = self::used($coupon, $order, $debit);
        $closing = self::closing($debit);
        if ($closing === null) {
            $unused = Decimal::sub(self::abs((string) $debit->delta), $used);
            if ((float) $used > 0 && (float) $unused > 0) {
                $this->ledger->releasePart($debit, $unused, 'wallet-unused:'.$coupon->id);
            }
            $this->ledger->settle('coupon', $coupon->id, (float) $used > 0);

            return;
        }
        $returns = self::returns($coupon);
        if ($closing->status === 'confirmed' && $returns === 0) {
            return; // Ya cobrado: un aviso repetido.
        }
        $missing = Decimal::sub($used, self::charged($coupon, $closing));
        $key = 'wallet-reuse:'.$coupon->id.':'.$returns;
        if ((float) $missing <= 0 || LedgerEntry::query()->where('idempotency_key', $key)->exists()) {
            return;
        }
        $entry = $this->ledger->debitWallet($debit->contact_id, $missing, 'order', $key, 'coupon', $coupon->id, allowPartial: true);
        $coupon->forceFill(['status' => 'redeemed', 'redeemed_order_id' => $order->id])->save();
        $short = Decimal::sub($missing, $entry === null ? '0' : self::abs((string) $entry->delta));
        // El cliente ya se había gastado ese saldo: no queda en negativo, pero la tienda lo ve en el registro de actividad.
        if ((float) $short > 0 && Cache::add('ws:'.$order->workspace_id.':wallet-short:'.$coupon->id, 1, now()->addDays(30))) {
            $this->audit->handle('loyalty.wallet_short', $order, ['order' => (string) $order->getAttribute('number'), 'coupon' => $coupon->code, 'missing' => $short, 'currency' => $this->current->get()->currency], $order->workspace_id);
        }
    }

    public function giveBack(CouponIssued $coupon, Order $order): void
    {
        $debit = self::debit($coupon);
        // Si lo pagó otro pedido, la cancelación de este no devuelve nada.
        if ($debit === null || ($coupon->redeemed_order_id !== null && $coupon->redeemed_order_id !== $order->id)) {
            return;
        }
        $closing = self::closing($debit);
        $charged = $closing === null ? '0' : self::charged($coupon, $closing);
        if ((float) $charged > 0) {
            $times = self::returns($coupon);
            $this->ledger->creditWallet($debit->contact_id, $charged, 'refund', 'wallet-return:'.$coupon->id.($times > 0 ? ':'.$times : ''), 'order', $order->id);
        }
        ReleaseWalletCoupon::dispatch($order->workspace_id, $coupon->id);
    }

    /** El débito que reservó el saldo al crear el cupón. */
    public static function debit(CouponIssued $coupon): ?LedgerEntry
    {
        return LedgerEntry::query()->where('idempotency_key', 'wallet-redeem:'.$coupon->id)->first();
    }

    /** Cómo terminó la reserva: confirmada, liberada o null si sigue abierta. */
    public static function closing(LedgerEntry $debit): ?LedgerEntry
    {
        return LedgerEntry::query()->where('idempotency_key', 'settle:'.$debit->id)->first();
    }

    /**
     * Lo que el cupón rebajó de verdad, en la moneda del saldo. Sin ese dato (plugin sin actualizar) cuenta completo, como
     * antes.
     */
    private static function used(CouponIssued $coupon, Order $order, LedgerEntry $debit): string
    {
        $held = self::abs((string) $debit->delta);
        $discount = $order->coupon_discounts[strtoupper($coupon->code)] ?? null;
        if (! is_numeric($discount) || (float) $coupon->amount <= 0 || (float) $discount >= (float) $coupon->amount) {
            return $held;
        }

        return Decimal::div(Decimal::mul($held, (string) max(0, (float) $discount), 6), (string) $coupon->amount);
    }

    /** Lo que el cliente tiene cobrado hoy por este cupón (sin contar una reserva abierta). */
    private static function charged(CouponIssued $coupon, LedgerEntry $closing): string
    {
        $moves = (string) LedgerEntry::query()->where(fn ($q) => $q->where('idempotency_key', 'like', 'wallet-return:'.$coupon->id.'%')
            ->orWhere('idempotency_key', 'like', 'wallet-reuse:'.$coupon->id.':%'))->sum('delta');

        return Decimal::sub('0', Decimal::add($closing->status === 'confirmed' ? (string) $closing->delta : '0', $moves));
    }

    /** Veces que el saldo de este cupón ya volvió al cliente (para que cada nuevo cobro tenga su propia clave). */
    private static function returns(CouponIssued $coupon): int
    {
        return LedgerEntry::query()->where('idempotency_key', 'like', 'wallet-return:'.$coupon->id.'%')->count();
    }

    private static function abs(string $amount): string
    {
        return Decimal::of(ltrim($amount, '-'));
    }
}
