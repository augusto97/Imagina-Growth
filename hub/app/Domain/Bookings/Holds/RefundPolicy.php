<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * Si se devuelve el pago de una cita que cancela el cliente (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.5): con la
 * anticipación del servicio (`refund_hours`; null: no se devuelve). Si cancela el negocio, se devuelve salvo que diga que no.
 * La página y el chat lo dicen **antes** de cancelar con esta misma regla.
 *
 * Lo que se devuelve (0.82.0, docs/diseno/anticipos-citas.md §5.4) es todo lo que pagó: el anticipo y lo que haya pagado del
 * saldo, cada uno por donde entró. `pending`, `returned`, `payments` y `tally` son las únicas que hacen esa cuenta. Lo que ya se le devolvió a
 * medias (0.84.0, `appointments.refunded_amount`) no se le debe otra vez.
 */
final class RefundPolicy
{
    /** ¿Pagó y todavía no se le devuelve? */
    public static function paid(Appointment $appointment): bool
    {
        return $appointment->payment_status === 'paid';
    }

    /** Lo que ha pagado y no se le ha devuelto: el anticipo (o el precio completo) y lo que pagó del saldo. */
    public static function pending(Appointment $appointment): string
    {
        $kept = match ($appointment->payment_status) {
            'paid' => true,
            'refund_due' => ! $appointment->hasDeposit() || BalanceBook::deposit($appointment)?->status !== 'refunded',
            default => false,
        };

        $left = Decimal::sub(Decimal::add($kept ? Decimal::of($appointment->price ?? '0') : '0.00', Decimal::of($appointment->balance_paid)), Decimal::of($appointment->refunded_amount ?? '0'));

        return (float) $left > 0 ? $left : '0.00';
    }

    /** Lo que ya se le devolvió de esa cita. */
    public static function returned(Appointment $appointment): string
    {
        $part = Decimal::of($appointment->refunded_amount ?? '0');
        if (! $appointment->hasDeposit()) {
            return $appointment->payment_status === 'refunded' ? Decimal::of($appointment->price ?? '0') : $part;
        }
        $back = $appointment->payment_status === 'refunded' || BalanceBook::deposit($appointment)?->status === 'refunded' ? Decimal::of($appointment->price ?? '0') : '0.00';
        $balance = PaymentLink::query()->where('balance_for', $appointment->id)->where('status', 'refunded')->whereNotNull('counts_in')->sum('paid_amount');

        return Decimal::add($back, Decimal::of((string) $balance), $part);
    }

    /**
     * Los pagos de esa cita que siguen recibidos, uno por uno: el que la reservó y los del saldo. Los que llegaron de más no
     * van: se devuelven aparte.
     *
     * @return list<PaymentLink>
     */
    public static function payments(Appointment $appointment): array
    {
        $deposit = BalanceBook::deposit($appointment);
        $balance = ! $appointment->hasDeposit() ? [] : PaymentLink::query()->where('balance_for', $appointment->id)->where('status', 'paid')->whereNotNull('counts_in')
            ->orderBy('paid_at')->orderBy('id')->get()->all();

        return array_values([...($deposit?->status === 'paid' ? [$deposit] : []), ...$balance]);
    }

    /**
     * La cuenta pago por pago (0.85.0): cuánto pagó, cuánto se le ha devuelto y cuánto queda, que es lo que todavía se puede anotar con «Ya
     * la devolví» (`RefundAppointment`). Sale de los cobros y no de en qué quedó la cita: cuenta también un aviso de la pasarela que la
     * cita no ha anotado y sirve para la que ya se cerró con una parte.
     *
     * @return array{total: string, returned: string, left: string, payments: list<PaymentLink>} `payments`: los que siguen recibidos, en el orden en que sale el dinero (del último del saldo al que la reservó)
     */
    public static function tally(Appointment $appointment): array
    {
        $deposit = BalanceBook::deposit($appointment);
        $balance = ! $appointment->hasDeposit() ? [] : PaymentLink::query()->where('balance_for', $appointment->id)->whereIn('status', ['paid', 'refunded'])->whereNotNull('counts_in')
            ->orderByDesc('paid_at')->orderByDesc('id')->get()->all();
        [$left, $returned, $payments] = ['0.00', '0.00', []];
        foreach ([...$balance, ...($deposit !== null ? [$deposit] : [])] as $payment) {
            $amount = Decimal::of($payment->paid_amount ?? $payment->amount);
            if ($payment->status === 'paid') {
                $left = Decimal::add($left, $amount);
                $returned = Decimal::add($returned, Decimal::of($payment->refunded_amount ?? '0'));
                $payments[] = $payment;
            } elseif ($payment->status === 'refunded') {
                $returned = Decimal::add($returned, $amount);
            }
        }

        return ['total' => Decimal::add($left, $returned), 'returned' => $returned, 'left' => $left, 'payments' => $payments];
    }

    /** ¿Se le devuelve si el cliente cancela ahora? */
    public static function onCancel(Appointment $appointment, ?BookingService $service): bool
    {
        $hours = $service?->refund_hours;

        return self::paid($appointment) && $hours !== null
            && CarbonImmutable::instance($appointment->starts_at)->subHours($hours)->greaterThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * Lo que se le dice al cliente del pago de una cita que ya se canceló; null si no había pagado. Si se le devolvió una parte (0.85.0),
     * cuánto de cuánto: nunca «no se devuelve» ni una cifra que no salió.
     */
    public static function told(Appointment $appointment, ?BookingService $service): ?string
    {
        $hours = $service?->refund_hours;
        [$back, $left] = [self::returned($appointment), self::pending($appointment)];
        $money = fn (string $amount): string => OrderActions::money($amount, (string) $appointment->currency);

        $told = match (true) {
            $appointment->payment_status === 'refund_due' => ((float) $back > 0 ? __('Ya te devolvimos :amount.', ['amount' => $money($back)]).' ' : '')
                .__('Te devolvemos :amount; el equipo te confirma cuando salga.', ['amount' => $money($left)]),
            $appointment->payment_status !== 'refunded' && ! self::paid($appointment) => null,
            (float) $back > 0 && (float) $left > 0 => __('Te devolvimos :amount de :total.', ['amount' => $money($back), 'total' => $money(Decimal::add($back, $left))]),
            $appointment->payment_status === 'refunded' => __('Te devolvimos :amount.', ['amount' => $money($back)]),
            $hours !== null && $hours > 0 && ! self::onCancel($appointment, $service) => trans_choice('{1} Como faltaba menos de :count hora, el pago no se devuelve.|[2,*] Como faltaban menos de :count horas, el pago no se devuelve.', $hours, ['count' => $hours]),
            default => __('El pago no se devuelve.'),
        };

        return is_string($told) ? $told : null;
    }
}
