<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Models\Order;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCommandRejected;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cupones de saldo que vencieron sin usarse (24 h, api-connector.md §5.5):
 * se desactiva el cupón en la tienda (`coupon.disable`) y se libera el saldo
 * reservado. Si un pedido aún sin pagar lo usa (PSE, contraentrega), se espera
 * a que se pague o se cancele. Si la tienda no responde, se reintenta en la
 * próxima pasada (salvo que el cupón ya haya vencido también en la tienda).
 *
 * Un pago fallido no libera el saldo enseguida (0.75.0): el cliente suele
 * intentar otra vez con el mismo pedido y su cupón. Si nunca paga, lo libera
 * esta limpieza; si el pedido se cancela, `ReleaseWalletCoupon`.
 */
final class ReleaseWalletHolds
{
    /** @var array<string, true> Sitios que no contestaron en esta pasada: no se espera 10 s por cada uno de sus cupones. */
    private array $down = [];

    public function __construct(private readonly DatabaseLoyaltyLedger $ledger, private readonly SendSiteCommand $command, private readonly WalletCoupons $wallet) {}

    /** @return int saldos liberados */
    public function handle(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $released = 0;
        $this->down = [];
        // Solo los que siguen abiertos (0.75.0): antes los ya cerrados ocupaban el cupo de cada pasada y, en una tienda con
        // muchos cupones de saldo, los nuevos no se liberaban nunca. Desde la 0.78.0 se recorren todos por tandas: los que
        // esperan (un pedido sin pagar, una tienda caída) tampoco les quitan el turno a los demás.
        $holds = LedgerEntry::query()->where('kind', 'wallet')->where('status', 'pending')->where('ref_type', 'coupon')
            ->where('created_at', '<=', $now->subHours(RedeemWallet::HOLD_HOURS))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loyalty_ledger as c')->whereColumn('c.workspace_id', 'loyalty_ledger.workspace_id')
                ->whereRaw("c.idempotency_key = CONCAT('settle:', loyalty_ledger.id)"))
            ->lazyById(500);
        foreach ($holds as $hold) {
            $coupon = CouponIssued::query()->find((string) $hold->ref_id);
            if ($coupon === null) {
                $this->ledger->settle('coupon', (string) $hold->ref_id, false);
                $released++;
            } elseif ($this->releaseCoupon($coupon, $now) && WalletCoupons::closing($hold)?->status === 'reversed') {
                $released++;
            }
        }

        return $released;
    }

    /**
     * Apaga el cupón en la tienda y, si su saldo seguía reservado, lo libera; salvo que lo use un pedido por pagar (se
     * espera a ver en qué queda) o uno ya pagado (se confirma). WooCommerce deja volver a usar el cupón de un pedido
     * cancelado: por eso se apaga también cuando el saldo ya se devolvió.
     *
     * @param  bool  $off  la tienda ya lo apagó y lo avisa (`/v1/s/wallet/release`): no hace falta pedírselo
     * @return bool false si la tienda no contestó: hay que volver a intentar
     */
    public function releaseCoupon(CouponIssued $coupon, ?CarbonImmutable $now = null, bool $off = false): bool
    {
        $hold = WalletCoupons::debit($coupon);
        if ($hold === null || $this->usedByOpenOrder($coupon)) {
            return true;
        }
        $open = WalletCoupons::closing($hold) === null;
        $order = $coupon->redeemed_order_id !== null ? Order::query()->find($coupon->redeemed_order_id) : null;
        if ($order !== null && $order->is_paid) {
            // Un pedido pagado lo usó y el evento no confirmó el débito: se confirma ahora.
            if ($open) {
                $this->wallet->confirm($coupon, $order);
            }

            return true;
        }
        if (! $off && in_array($coupon->status, ['active', 'pending', 'redeemed'], true) && ! $this->disable($coupon, $now ?? CarbonImmutable::now())) {
            return false;
        }
        if ($open) {
            $this->ledger->settle('coupon', $coupon->id, false);
        }
        if ($coupon->status !== 'redeemed') {
            $coupon->forceFill(['status' => 'expired'])->save();
        }

        return true;
    }

    private function usedByOpenOrder(CouponIssued $coupon): bool
    {
        return Order::query()->where('site_id', $coupon->site_id)->where('is_paid', false)
            ->whereNotIn('status', ['cancelled', 'failed', 'refunded', 'trash', 'checkout-draft'])
            ->where(fn ($q) => $q->whereJsonContains('coupon_codes', $coupon->code)->orWhereJsonContains('coupon_codes', strtolower($coupon->code)))
            ->exists();
    }

    private function disable(CouponIssued $coupon, CarbonImmutable $now): bool
    {
        $site = Site::query()->find($coupon->site_id);
        if ($site === null || ! $site->isActive()) {
            return true;
        }
        // Si en la tienda ya venció (fin del día de expires_at), nadie lo puede usar: se libera igual.
        $expired = $coupon->expires_at !== null && $coupon->expires_at->lt($now);
        if (isset($this->down[$site->id])) {
            return $expired;
        }
        try {
            $this->command->handle($site, 'coupon.disable', ['code' => $coupon->code], timeout: 10);

            return true;
        } catch (RuntimeException $e) {
            Log::warning('igr.loyalty.wallet_disable_failed', ['coupon' => $coupon->id, 'site' => $site->id]);
            if (! $e instanceof SiteCommandRejected || $e->httpStatus >= 500) {
                $this->down[$site->id] = true;
            }

            // Un cupón que ya no existe en la tienda (lo borraron) tampoco lo puede usar nadie.
            return $expired || ($e instanceof SiteCommandRejected && $e->errorCode === 'not_found');
        }
    }
}
