<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltySettlement;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Loyalty\Support\OrderPoints;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * Los puntos, el cashback y el saldo de un pedido a lo largo de su vida
 * (modulos.md M13, «Antifraude»):
 *
 * - `order.paid`: puntos **pendientes** (clave `order:{id}`); se confirma el
 *   débito del cupón de saldo que usó; se recalcula el nivel.
 * - `order.completed`: la confirmación queda para dentro de `pending_days`
 *   (periodo de devolución). Si la tienda nunca lo marca completado, se
 *   confirma igual 30 días después de pagado más ese periodo.
 * - Al confirmarse: los puntos pasan a disponibles y se acredita el cashback.
 * - `order.refunded`: revierte la parte proporcional (los pendientes; o, si ya
 *   se confirmaron, resta del saldo). Un reembolso total devuelve el saldo que
 *   se usó en el pedido.
 * - `order.cancelled`: revierte lo pendiente, apaga el cupón de saldo en la
 *   tienda y devuelve el saldo. `order.failed` hace lo mismo menos liberar un
 *   saldo aún reservado (0.75.0): el cliente suele pagar en el segundo intento.
 * - Un pedido que vuelve a estar pagado después de cancelarse recupera sus
 *   puntos y vuelve a cobrar el saldo que usó.
 * - Un pedido que la tienda borra (0.78.0) quita lo mismo que un reembolso
 *   total; si lo restaura, vuelve todo.
 */
final class OrderLifecycle
{
    /** Días de respaldo si la tienda nunca marca el pedido como completado. */
    public const FALLBACK_DAYS = 30;

    /** Así empieza la referencia de lo que se resta al borrar un pedido. */
    private const TRASH = 'trash:';

    public function __construct(
        private readonly DatabaseLoyaltyLedger $ledger,
        private readonly EvaluateTier $tiers,
        private readonly CurrentWorkspace $current,
        private readonly WalletCoupons $wallet,
    ) {}

    public function paid(Order $order): void
    {
        $contactId = $order->contact_id;
        if (! $order->is_paid || $contactId === null) {
            return;
        }
        foreach ($this->wallet->of($order) as $coupon) {
            $this->wallet->confirm($coupon, $order);
        }
        $program = $this->ledger->program();
        if ($program !== null && $program->isActive()) {
            $rules = $program->rules();
            $tierId = Contact::query()->whereKey($contactId)->value('tier_id');
            $tier = is_string($tierId) ? LoyaltyTier::query()->whereKey($tierId)->first() : null;
            $points = OrderPoints::forOrder($order, $rules, $tier?->multiplier() ?? 1.0, $this->current->get()->timezone ?: 'America/Bogota');
            // Si se había cancelado y ahora sí está pagado, los puntos de antes ya se anularon: se dan otra vez.
            $earned = self::earned($order);
            $again = $earned !== null && self::closing($earned)?->status === 'reversed';
            if ($points > 0) {
                $this->ledger->earnPoints($contactId, $points, 'order', $again ? 'order:'.$order->id.':again:'.$earned->id : 'order:'.$order->id, 'order', $order->id, pending: true);
            }
            $paidAt = CarbonImmutable::instance($order->paid_at ?? now());
            $due = $order->status === 'completed'
                ? CarbonImmutable::now()->addDays($rules->pendingDays)
                : $paidAt->addDays(self::FALLBACK_DAYS + $rules->pendingDays);
            $this->schedule($order, $due, $again);
        }
        $this->tiers->handle($contactId);
    }

    public function completed(Order $order, CarbonImmutable $at): void
    {
        $program = $this->ledger->program();
        if ($program === null || $order->contact_id === null) {
            return;
        }
        $due = $at->addDays($program->rules()->pendingDays);
        $settlement = LoyaltySettlement::query()->where('ref_type', 'order')->where('ref_id', $order->id)->first();
        if ($settlement === null) {
            // Llegó completado sin pasar por pagado (contraentrega): se procesa como pagado primero.
            $this->paid($order);
            $settlement = LoyaltySettlement::query()->where('ref_type', 'order')->where('ref_id', $order->id)->first();
        }
        if ($settlement !== null && $settlement->status === 'scheduled' && $due->lt($settlement->due_at)) {
            $settlement->forceFill(['due_at' => $due])->save();
        }
        if ($settlement !== null && $settlement->status === 'scheduled' && $settlement->due_at->lte(now())) {
            $this->settle($settlement);
        }
    }

    /** Confirma (o revierte, si el pedido ya no vale) los puntos de un pedido al cumplirse su periodo. */
    public function settle(LoyaltySettlement $settlement): void
    {
        $order = Order::query()->find($settlement->ref_id);
        $valid = $order !== null && $order->is_paid && ! in_array($order->status, ['cancelled', 'refunded', 'failed'], true)
            && (float) $order->refunded < (float) $order->total;
        $this->ledger->settle('order', $settlement->ref_id, $valid);
        $contactId = $order?->contact_id;
        if ($valid && $contactId !== null) {
            $this->cashback($order);
            $this->tiers->handle($contactId);
        }
        $settlement->forceFill(['status' => $valid ? 'done' : 'cancelled'])->save();
    }

    public function refunded(Order $order, string $refundId, string $amount, bool $partial): void
    {
        $full = ! $partial || (float) $order->refunded >= (float) $order->total;
        $ratio = (float) $order->total > 0 ? min(1.0, (float) $amount / (float) $order->total) : 1.0;
        $earn = self::earned($order);
        if ($earn !== null) {
            $settled = self::closing($earn);
            if ($settled === null) {
                if ($full) {
                    $this->ledger->settle('order', $order->id, false);
                    $this->cancelSettlement($order);
                } else {
                    $this->ledger->reversePending($earn, (int) round($earn->points() * $ratio), 'refund:'.$order->id.':'.$refundId);
                }
            } elseif ($settled->status === 'confirmed') {
                // Después del periodo de devolución: se resta del saldo (puede quedar en negativo).
                $already = -(int) LedgerEntry::query()->where('ref_type', 'order')->where('ref_id', $order->id)->where('reason', 'refund')->where('kind', 'points')->sum('delta');
                $points = $full ? $settled->points() - $already : min((int) round($earn->points() * $ratio), $settled->points() - $already);
                if ($points > 0) {
                    $this->ledger->debitPoints($settled->contact_id, $points, 'refund', 'refund:'.$order->id.':'.$refundId, 'order', $order->id, requireBalance: false, parentId: $settled->id);
                }
            }
        }
        $cashback = LedgerEntry::query()->where('idempotency_key', 'cashback:order:'.$order->id)->first();
        if ($cashback !== null) {
            // Lo que ya se descontó de este cashback (devoluciones parciales, o el aviso repetido de la total) no se vuelve
            // a quitar (0.75.0).
            $already = ltrim((string) LedgerEntry::query()->where('idempotency_key', 'like', 'cashback-refund:'.$order->id.':%')->sum('delta'), '-');
            $left = Decimal::sub((string) $cashback->delta, $already);
            $back = $full ? $left : Decimal::mul((string) $cashback->delta, (string) $ratio);
            $back = (float) $back > (float) $left ? $left : $back;
            $this->ledger->debitWallet($cashback->contact_id, $back, 'refund', 'cashback-refund:'.$order->id.':'.$refundId, 'order', $order->id, allowPartial: true);
        }
        if ($full) {
            foreach ($this->wallet->of($order) as $coupon) {
                $this->wallet->giveBack($coupon, $order);
            }
        }
        $contactId = $order->contact_id;
        if ($contactId !== null) {
            $this->tiers->handle($contactId);
        }
    }

    /** @param  bool  $failed  el pago falló: el saldo que sigue reservado no se libera todavía (0.75.0) */
    public function cancelled(Order $order, bool $failed = false): void
    {
        if ($order->is_paid) {
            return; // Un aviso viejo que llegó tarde: el pedido ya está pagado.
        }
        $this->ledger->settle('order', $order->id, false);
        $this->cancelSettlement($order);
        foreach ($this->wallet->of($order) as $coupon) {
            $debit = WalletCoupons::debit($coupon);
            if (! $failed || ($debit !== null && WalletCoupons::closing($debit) !== null)) {
                $this->wallet->giveBack($coupon, $order);
            }
        }
        $contactId = $order->contact_id;
        if ($contactId !== null) {
            $this->tiers->handle($contactId);
        }
    }

    /** La tienda borró el pedido o lo mandó a la papelera: ya no dio puntos ni cashback, y el saldo que usó vuelve. */
    public function deleted(Order $order, CarbonImmutable $at): void
    {
        if ($order->status === 'trash') { // si ya lo restauró, el aviso de borrado llegó tarde
            $this->refunded($order, self::TRASH.$at->getTimestamp(), (string) $order->total, false);
        }
    }

    /** Volvió de la papelera: `paid` da otra vez los puntos anulados y cobra el saldo; lo que se había restado, se devuelve. */
    public function restored(Order $order): void
    {
        if ($order->status === 'trash') {
            return;
        }
        $this->paid($order);
        if (! $order->is_paid) {
            return;
        }
        // La clave de lo devuelto empieza igual que la de lo restado: la suma dice lo que falta, también si lo borran otra vez.
        $moves = fn (string $prefix) => LedgerEntry::query()->where('idempotency_key', 'like', $prefix.$order->id.':'.self::TRASH.'%');
        $points = $moves('refund:')->orderByDesc('id')->first();
        $taken = -(int) $moves('refund:')->sum('delta');
        if ($points !== null && $points->kind === 'points' && $taken > 0) {
            $this->ledger->restorePoints($points->contact_id, $taken, $points->idempotency_key.':back', $order->id);
        }
        $cashback = $moves('cashback-refund:')->orderByDesc('id')->first();
        $credit = Decimal::sub('0', (string) $moves('cashback-refund:')->sum('delta'));
        if ($cashback !== null && (float) $credit > 0) {
            $this->ledger->creditWallet($cashback->contact_id, $credit, 'refund', $cashback->idempotency_key.':back', 'order', $order->id);
        }
        if ($order->contact_id !== null) {
            $this->tiers->handle($order->contact_id);
        }
    }

    private function schedule(Order $order, CarbonImmutable $due, bool $again): void
    {
        $existing = LoyaltySettlement::query()->where('ref_type', 'order')->where('ref_id', $order->id)->first();
        if ($existing === null) {
            LoyaltySettlement::query()->create(['ref_type' => 'order', 'ref_id' => $order->id, 'due_at' => $due, 'status' => 'scheduled']);
        } elseif ($again && $existing->status === 'cancelled') {
            $existing->forceFill(['due_at' => $due, 'status' => 'scheduled'])->save();
        }
    }

    /** Los puntos que dio el pedido (los últimos, si se anularon y se volvieron a dar). */
    private static function earned(Order $order): ?LedgerEntry
    {
        return LedgerEntry::query()->where('ref_type', 'order')->where('ref_id', $order->id)->where('kind', 'points')->where('status', 'pending')
            ->where('reason', 'order')->orderByDesc('id')->first();
    }

    private static function closing(LedgerEntry $pending): ?LedgerEntry
    {
        return LedgerEntry::query()->where('idempotency_key', 'settle:'.$pending->id)->first();
    }

    private function cancelSettlement(Order $order): void
    {
        LoyaltySettlement::query()->where('ref_type', 'order')->where('ref_id', $order->id)->where('status', 'scheduled')->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    /** Cashback: un porcentaje del pedido como saldo a favor, cuando sus puntos se confirman. */
    private function cashback(Order $order): void
    {
        $program = $this->ledger->program();
        $contactId = $order->contact_id;
        if ($program === null || ! $program->isActive() || $contactId === null) {
            return;
        }
        $rules = $program->rules();
        if ((float) $rules->cashbackPct <= 0) {
            return;
        }
        $base = OrderPoints::baseAmount($order, $rules);
        $refundedRatio = (float) $order->total > 0 ? (float) $order->refunded / (float) $order->total : 0.0;
        $amount = Decimal::div(Decimal::mul(Decimal::mul($base, (string) max(0, 1 - $refundedRatio), 6), $rules->cashbackPct, 6), 100);
        if ((float) $amount > 0) {
            $this->ledger->creditWallet($contactId, $amount, 'cashback', 'cashback:order:'.$order->id, 'order', $order->id);
        }
    }
}
