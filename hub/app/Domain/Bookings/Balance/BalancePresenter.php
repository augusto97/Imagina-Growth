<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Models\User;
use App\Support\Money\Decimal;
use Illuminate\Support\Facades\Gate;

/** El dinero de una cita que se reservó con un anticipo, para el panel (0.82.0): ninguna pantalla hace la resta. */
final class BalancePresenter
{
    /**
     * «Pagó $24.000 de $80.000 · Faltan $56.000». Null si no hubo anticipo. `refunded`: lo que se le devolvió a medias (0.84.0).
     *
     * @return array{total: string, reserved: string, paid: string, due: string, waived: string, refunded: string|null, currency: string|null}|null
     */
    public static function summary(Appointment $a): ?array
    {
        return ! $a->hasDeposit() ? null : [
            'total' => Decimal::of($a->total), 'reserved' => Decimal::of($a->price ?? '0'), 'paid' => RefundPolicy::pending($a),
            'due' => Decimal::of($a->balance_due), 'waived' => Decimal::of($a->balance_waived),
            'refunded' => $a->refunded_amount, 'currency' => $a->currency,
        ];
    }

    /**
     * Lo de la lista más el enlace vigente, cada pago del saldo y qué puede hacer quien mira.
     *
     * @return array<string, mixed>|null
     */
    public static function detail(Appointment $a): ?array
    {
        $summary = self::summary($a);
        if ($summary === null) {
            return null;
        }
        $live = BalanceBook::live($a);
        $rows = PaymentLink::query()->where('balance_for', $a->id)->whereIn('status', ['paid', 'refunded'])->orderBy('paid_at')->orderBy('id')->get();
        $users = User::query()->whereIn('id', $rows->pluck('created_by')->filter()->unique()->values()->all())->pluck('name', 'id');
        $manages = Gate::allows('ws.manageServices');
        $owes = BalanceBook::chargeable($a) && (float) $a->balance_due > 0;

        return $summary + [
            'link' => $live !== null ? PaymentLinks::present($live) + ['processing' => $live->processing_at !== null] : null,
            'payments' => $rows->map(fn (PaymentLink $l): array => [
                'id' => $l->publicId(), 'status' => $l->status, 'manual' => $l->provider === PaymentLink::MANUAL,
                // `amount` es lo que contó para la cita; `extra`, lo que llegó de más y hay que devolver.
                'amount' => $l->counts_in !== null ? Decimal::of($l->paid_amount) : '0.00', 'extra' => $l->status === 'paid' ? self::extra($l) : '0.00',
                'refunded' => $l->refunded_amount, 'currency' => $l->currency,
                'provider_label' => PaymentTexts::provider($l->provider), 'method' => $l->payment_method !== null ? PaymentTexts::method($l->payment_method) : null,
                'payment_id' => $l->provider !== PaymentLink::MANUAL ? $l->provider_payment_id : null, 'paid_at' => $l->paid_at?->toIso8601ZuluString(),
                'by' => $l->provider === PaymentLink::MANUAL ? ($users[(string) $l->created_by] ?? null) : null, 'note' => $l->note,
                'can_undo' => $l->provider === PaymentLink::MANUAL && $l->status === 'paid' && ($manages || RecordBalancePayment::recent($l)),
            ])->values()->all(),
            'can_charge' => $owes && $live?->processing_at === null, 'can_record' => $owes, 'can_waive' => $owes && $manages && $live?->processing_at === null,
        ];
    }

    /** Lo que llegó de más por un pago del saldo y hay que devolver; «0.00» si no sobra nada. */
    public static function extra(PaymentLink $l): string
    {
        return match (true) {
            $l->counts_in === null => Decimal::of($l->paid_amount),
            $l->received_amount !== null => Decimal::sub(Decimal::of($l->received_amount), $l->counted()),
            default => '0.00',
        };
    }
}
