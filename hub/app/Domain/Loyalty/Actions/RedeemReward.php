<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Loyalty\Jobs\SettleRedemption;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Loyalty\Queries\MyCoupons;
use App\Domain\Loyalty\Support\MoneyText;
use App\Domain\Loyalty\Support\PointsName;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Sites\Support\SiteLine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Canje de puntos por una recompensa (modulos.md M13): resta los puntos y
 * emite un cupón único de WooCommerce por comando firmado (CouponIssuer,
 * `source_type: loyalty`) o, si la recompensa es saldo, lo acredita. Un canje a la vez por contacto.
 *
 * Desde la 0.84.0, canjear otra vez una recompensa cuyo cupón sigue sin usar devuelve ese mismo, sin gastar más puntos. Y si
 * la tienda no alcanza a crearlo en 3 segundos queda en camino (`status` `pending`): lo termina la cola y aparece en «Tus
 * cupones», o los puntos vuelven solos en un día (`SettleRedemption`). Si la tienda dice que no, vuelven en el momento.
 */
final class RedeemReward
{
    /** Lo que se le espera a la tienda para crear el cupón antes de devolver los puntos. */
    private const GIVE_UP_HOURS = 24;

    public function __construct(private readonly DatabaseLoyaltyLedger $ledger, private readonly CouponIssuer $coupons) {}

    /**
     * @return array{coupon: CouponIssued|null, wallet: string|null, balance: int, again: bool} `again`: ya tenía ese cupón
     *
     * @throws RuntimeException con un mensaje para la persona
     */
    public function handle(string $contactId, LoyaltyReward $reward, ?string $siteId = null): array
    {
        $program = $this->ledger->program();
        if ($program === null || ! $program->isActive() || $reward->status !== 'active' || $reward->program_id !== $program->id) {
            throw new RuntimeException(__('Esta recompensa no está disponible.'));
        }
        $rules = $program->rules();
        $lock = Cache::lock('igr:loyalty:redeem:'.$contactId, 30);
        if (! $lock->get()) {
            throw new RuntimeException(__('Ya estamos procesando otro canje. Intenta de nuevo en un momento.'));
        }
        try {
            $balance = $this->ledger->pointsBalance($contactId);
            $mine = $reward->kind !== 'wallet' ? MyCoupons::ofReward($contactId, $reward, $siteId) : null;
            if ($mine !== null) {
                return ['coupon' => $mine, 'wallet' => null, 'balance' => $balance, 'again' => true];
            }
            if ($balance < $reward->points_cost) {
                throw new RuntimeException(__('No tienes puntos suficientes.'));
            }
            if ($balance < $rules->minRedeemPoints) {
                throw new RuntimeException(__('Puedes canjear cuando tengas :points :name o más.', ['points' => MoneyText::points($rules->minRedeemPoints), 'name' => PointsName::of($program, $rules->minRedeemPoints)]));
            }
            $debit = $this->ledger->debitPoints($contactId, $reward->points_cost, 'redeem', 'redeem:'.Str::ulid(), 'reward', $reward->id);

            if ($reward->kind === 'wallet') {
                $this->ledger->creditWallet($contactId, (string) $reward->value, 'redeem', 'redeem-wallet:'.$debit->id, 'reward', $reward->id);
                $this->ledger->announceRedeemed($debit, ['reward_id' => $reward->publicId(), 'reward_kind' => $reward->kind]);

                return ['coupon' => null, 'wallet' => $this->ledger->walletBalance($contactId), 'balance' => $this->ledger->pointsBalance($contactId), 'again' => false];
            }

            try {
                $coupon = $this->coupons->issue($this->spec($reward, $contactId, $rules->couponExpiryDays, $siteId));
                $this->ledger->announceRedeemed($debit, ['reward_id' => $reward->publicId(), 'reward_kind' => $reward->kind, 'coupon_code' => $coupon->code]);
            } catch (CouponIssueException $e) {
                $refused = $e->getPrevious() instanceof SiteCommandRejected && $e->getPrevious()->isFinal();
                if ($e->coupon === null || $refused) {
                    // Los puntos vuelven: el canje no se completó.
                    $this->ledger->earnBack($contactId, $reward->points_cost, 'redeem-undo:'.$debit->id, $debit->id);

                    throw new RuntimeException(__('No pudimos crear tu cupón ahora. Tus puntos no se descontaron; intenta de nuevo.'), 0, $e);
                }
                $coupon = $e->coupon;
                FinishCoupon::later($coupon, new SettleRedemption($coupon->workspace_id, $debit->id, $coupon->id, true),
                    new SettleRedemption($coupon->workspace_id, $debit->id, $coupon->id, false), self::GIVE_UP_HOURS);
            }

            return ['coupon' => $coupon, 'wallet' => null, 'balance' => $this->ledger->pointsBalance($contactId), 'again' => false];
        } finally {
            $lock->release();
        }
    }

    private function spec(LoyaltyReward $reward, string $contactId, int $defaultDays, ?string $siteId): CouponSpec
    {
        $config = (array) ($reward->config ?? []);
        $product = isset($config['product_id']) && $config['product_id'] !== '' ? [(string) $config['product_id']] : [];
        [$kind, $amount] = match ($reward->kind) {
            'coupon_percent' => ['percent', (string) $reward->value],
            'free_shipping' => ['free_shipping', '0.00'],
            // Producto gratis: descuento fijo hasta el valor del producto, solo si está en el carrito.
            default => ['fixed_cart', (string) $reward->value],
        };
        $minimum = isset($config['min_order']) && is_numeric($config['min_order']) && (float) $config['min_order'] > 0 ? number_format((float) $config['min_order'], 2, '.', '') : null;

        return new CouponSpec(
            kind: $kind,
            amount: number_format((float) $amount, 2, '.', ''),
            sourceType: 'loyalty',
            sourceId: $reward->id,
            contactId: $contactId,
            expiresInDays: max(1, min(365, (int) ($config['expires_in_days'] ?? $defaultDays))),
            prefix: 'PUNTOS',
            minimumAmount: $minimum,
            productIds: $reward->kind === 'free_product' ? $product : [],
            siteId: $siteId,
            description: __('Canje de puntos: :name', ['name' => mb_substr($reward->name, 0, 120)]),
            maxSeconds: SiteLine::VISIT_SECONDS,
        );
    }
}
