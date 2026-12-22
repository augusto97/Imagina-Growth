<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Loyalty\Actions\OrderLifecycle;
use App\Domain\Referrals\Models\Affiliate;
use App\Domain\Referrals\Models\AffiliateConversion;
use App\Domain\Referrals\Models\Referral;
use App\Domain\Referrals\Support\Commission;
use App\Domain\Referrals\Support\OrderState;
use App\Domain\Referrals\Support\Programs;
use App\Domain\Referrals\Support\ProgramSettings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Sigue el estado del pedido de un referido o de un afiliado (modulos.md M14):
 *
 * - Cancelado, fallido o reembolsado del todo → referido `rejected` y comisión `void`
 *   (una comisión ya pagada no se toca).
 * - Reembolso parcial → la comisión se recalcula y el referido se rechaza si quedó
 *   debajo de la compra mínima.
 * - Completado (o pagado, si el programa califica al pagar) → empieza el periodo de
 *   devolución: `qualifies_at`. La calificación la hace QualifyDueReferrals.
 * - Pagado que la tienda nunca completa (0.78.0): cuenta a los 30 días del pago, como los
 *   puntos (`OrderLifecycle::FALLBACK_DAYS`), más el periodo de devolución. Si después se
 *   completa, la fecha solo se adelanta; si deja de estar pagado, vuelve a esperar. Uno que
 *   esperaba la aprobación del negocio (QualifyDueReferrals) y se completa sigue el camino normal.
 *
 * Debe correr dentro del contexto del espacio de trabajo.
 */
final class SyncReferralOrder
{
    public function __construct(private readonly Programs $programs) {}

    public function handle(Order $order, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $settings = $this->programs->settings();
        $days = $settings?->returnDays() ?? (int) ProgramSettings::defaultRules()['return_days'];
        $onPaid = $settings?->qualifiesOnPaid() ?? false;

        // La tienda restauró un pedido que había borrado (0.78.0): vuelve a empezar la espera.
        if (! OrderState::isVoid($order)) {
            Referral::query()->where('order_id', $order->id)->where('status', Referral::REJECTED)->where('rejected_reason', OrderState::DELETED)
                ->update(['status' => Referral::ORDERED, 'rejected_reason' => null]);
            AffiliateConversion::query()->where('order_id', $order->id)->where('status', 'void')->where('void_reason', OrderState::DELETED)
                ->update(['status' => 'pending', 'void_reason' => null]);
        }
        $referral = Referral::query()->where('order_id', $order->id)->whereIn('status', [Referral::ORDERED, Referral::QUALIFIED])->first();
        if ($referral !== null) {
            $this->referral($referral, $order, $settings, $days, $onPaid, $now);
        }
        foreach (AffiliateConversion::query()->where('order_id', $order->id)->whereIn('status', ['pending', 'approved'])->get() as $conversion) {
            $this->conversion($conversion, $order, $days, $onPaid, $now);
        }
    }

    private function referral(Referral $referral, Order $order, ?ProgramSettings $settings, int $days, bool $onPaid, CarbonImmutable $now): void
    {
        $amount = OrderState::amountWs($order);
        $min = $settings?->minOrder();
        $changes = ['order_amount_ws' => $amount];
        if (OrderState::isVoid($order)) {
            $changes += ['status' => Referral::REJECTED, 'rejected_reason' => OrderState::voidReason($order), 'qualifies_at' => null];
        } elseif ($min !== null && $amount !== null && BigDecimal::of($amount)->isLessThan(BigDecimal::of($min))) {
            $changes += ['status' => Referral::REJECTED, 'rejected_reason' => 'below_minimum', 'qualifies_at' => null];
        } elseif ($referral->status === Referral::ORDERED && $referral->review_status === Referral::HELD && OrderState::isComplete($order, false)) {
            $changes += ['review_status' => null, 'qualifies_at' => $now->addDays($days)];
        } elseif ($referral->status === Referral::ORDERED) {
            $changes['qualifies_at'] = self::qualifiesAt($referral->qualifies_at, $order, $days, $onPaid, $now);
        }
        $referral->forceFill($changes)->save();
    }

    private function conversion(AffiliateConversion $conversion, Order $order, int $days, bool $onPaid, CarbonImmutable $now): void
    {
        if (OrderState::isVoid($order)) {
            $conversion->forceFill(['status' => 'void', 'void_reason' => OrderState::voidReason($order), 'qualifies_at' => null])->save();

            return;
        }
        $affiliate = Affiliate::query()->find($conversion->affiliate_id);
        $changes = [];
        if ($affiliate !== null) {
            $calc = Commission::for($affiliate, $order);
            $changes = ['amount_ws' => $calc['amount'], 'commission_ws' => $calc['commission']];
        }
        if ($conversion->held_at !== null && OrderState::isComplete($order, false)) {
            $changes += ['held_at' => null, 'qualifies_at' => $now->addDays($days)];
        } elseif ($conversion->status === 'pending') {
            $changes['qualifies_at'] = self::qualifiesAt($conversion->qualifies_at, $order, $days, $onPaid, $now);
        }
        if ($changes !== []) {
            $conversion->forceFill($changes)->save();
        }
    }

    private static function qualifiesAt(?CarbonInterface $current, Order $order, int $days, bool $onPaid, CarbonImmutable $now): ?CarbonInterface
    {
        if (OrderState::isComplete($order, $onPaid)) {
            $due = $now->addDays($days);

            return $current === null || $due->lt($current) ? $due : $current;
        }
        if (! $order->is_paid) {
            return null;
        }

        return $current ?? CarbonImmutable::instance($order->paid_at ?? $now)->addDays(OrderLifecycle::FALLBACK_DAYS + $days);
    }
}
