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
use Illuminate\Database\Eloquent\Builder;

/**
 * Si se devuelve el pago de una cita que cancela el cliente (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.5): con la
 * anticipación del servicio (`refund_hours`; null: no se devuelve). Si cancela el negocio, se devuelve salvo que diga que no.
 * La página y el chat lo dicen **antes** de cancelar con esta misma regla.
 *
 * Lo que se devuelve (0.82.0, docs/diseno/anticipos-citas.md §5.4) es todo lo que pagó: el anticipo y lo que haya pagado del
 * saldo, cada uno por donde entró. Lo que ya se le devolvió a medias (0.84.0, `appointments.refunded_amount`) no se le debe otra vez. Si el
 * equipo acordó devolver solo una parte al cancelar (0.85.0, `appointments.refund_agreed`), lo que se debe es lo que falta de esa parte (`owed`) y
 * lo demás se lo queda el negocio.
 *
 * `left` es lo que queda cobrado y `pending`, lo que hay que devolver: solo aquí se hacen esas cuentas.
 */
final class RefundPolicy
{
    /** ¿Pagó y todavía no se le devuelve? */
    public static function paid(Appointment $appointment): bool
    {
        return $appointment->payment_status === 'paid';
    }

    /**
     * Lo que hay que devolverle de una cita «por devolver»: todo lo que queda o, si se acordó una parte, lo que falta de ella. De una pagada
     * que sigue en pie, lo que se le devolvería si se cancela. «0.00» si no se le debe nada.
     */
    public static function pending(Appointment $appointment): string
    {
        return self::figures($appointment)[2];
    }

    /**
     * Lo que se le ha devuelto, lo que queda cobrado y lo que falta devolverle, para decirlo junto. Con una parte acordada sale de los pagos:
     * cuenta también el aviso de la pasarela que la cita todavía no anota.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function figures(Appointment $appointment): array
    {
        [$back, $left] = [self::returned($appointment), self::left($appointment)];
        if ($appointment->payment_status === 'refund_due') {
            $tally = $appointment->refund_agreed !== null ? self::tally($appointment) : null;
            if ($tally !== null && (float) $tally['total'] > 0) {
                [$back, $left] = [$tally['returned'], $tally['left']];
            }

            return [$back, $left, self::owed($appointment, Decimal::add($back, $left), $left)];
        }

        return [$back, $left, self::paid($appointment) && $appointment->status !== 'cancelled' ? $left : '0.00'];
    }

    /**
     * Lo que se le debía cuando de los `$total` que pagó quedaban `$left`: todo o, si el equipo acordó una parte al cancelar, lo que faltaba
     * de ella. Lo acordado cuenta lo que ya se le había devuelto.
     */
    public static function owed(Appointment $appointment, string $total, string $left): string
    {
        if ($appointment->refund_agreed === null) {
            return $left;
        }
        $rest = Decimal::sub(Decimal::of($appointment->refund_agreed), Decimal::sub($total, $left));

        return (float) $rest <= 0 ? '0.00' : ((float) $rest < (float) $left ? $rest : $left);
    }

    /** Lo que ha pagado y no se le ha devuelto, que es lo que queda cobrado: el anticipo (o el precio completo) y lo que pagó del saldo. */
    public static function left(Appointment $appointment): string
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
     * De qué pagos sale lo que hay que devolverle y cuánto de cada uno, como los fue pagando: el que la reservó y los del saldo. Los que
     * llegaron de más no van: se devuelven aparte.
     *
     * @return list<array{payment: PaymentLink, amount: string}>
     */
    public static function due(Appointment $appointment): array
    {
        $tally = self::tally($appointment);

        return array_reverse(self::split($tally['payments'], $tally['due']));
    }

    /**
     * Lo que hay que devolver de cada pago en las citas por devolver con una parte acordada (0.85.0), para una lista: ID del cobro → cuánto,
     * «0.00» si de ese no sale nada. Los que no están aquí se devuelven completos.
     *
     * @param  Builder<Appointment>|null  $among  solo esas citas; null: todas las del negocio
     * @return array<string, string>
     */
    public static function agreedByPayment(?Builder $among = null): array
    {
        $rows = ($among ?? Appointment::query())->where('payment_status', 'refund_due')->whereNotNull('refund_agreed')
            ->get(['id', 'workspace_id', 'payment_status', 'payment_link_id', 'total', 'refund_agreed']);
        if ($rows->isEmpty()) {
            return [];
        }
        $payments = self::paymentsOf(array_values($rows->all()));
        $out = [];
        foreach ($rows as $row) {
            $tally = self::count($row, $payments);
            foreach ($tally['payments'] as $payment) {
                $out[$payment->id] = '0.00';
            }
            foreach (self::split($tally['payments'], $tally['due']) as $part) {
                $out[$part['payment']->id] = $part['amount'];
            }
        }

        return $out;
    }

    /**
     * La cuenta pago por pago (0.85.0): cuánto pagó, cuánto se le ha devuelto, cuánto queda, que es lo que todavía se puede anotar con «Ya
     * la devolví» (`RefundAppointment`), y cuánto de eso hay que devolverle (`due`). Sale de los cobros y no de en qué quedó la cita: cuenta
     * también un aviso de la pasarela que la cita no ha anotado y sirve para la que ya se cerró con una parte.
     *
     * @return array{total: string, returned: string, left: string, due: string, payments: list<PaymentLink>} `payments`: los que siguen recibidos, en el orden en que sale el dinero (del último del saldo al que la reservó)
     */
    public static function tally(Appointment $appointment): array
    {
        return self::count($appointment, self::paymentsOf([$appointment]));
    }

    /**
     * @param  list<Appointment>  $appointments
     * @return list<PaymentLink> los que las pagaron, sigan recibidos o ya devueltos, del último al primero
     */
    private static function paymentsOf(array $appointments): array
    {
        $ids = fn (callable $of): array => array_values(array_filter(array_map($of, $appointments)));

        return array_values(PaymentLink::query()->whereIn('status', ['paid', 'refunded'])->where(fn ($q) => $q->whereIn('id', $ids(fn (Appointment $a) => $a->payment_link_id))
            ->orWhere(fn ($q) => $q->whereNotNull('counts_in')->whereIn('balance_for', $ids(fn (Appointment $a) => $a->hasDeposit() ? $a->id : null))))
            ->orderByDesc('paid_at')->orderByDesc('id')->get()->all());
    }

    /**
     * @param  list<PaymentLink>  $all  de `paymentsOf`, también los de otras citas
     * @return array{total: string, returned: string, left: string, due: string, payments: list<PaymentLink>}
     */
    private static function count(Appointment $appointment, array $all): array
    {
        $balance = ! $appointment->hasDeposit() ? [] : array_filter($all, fn (PaymentLink $l) => $l->balance_for === $appointment->id);
        $deposit = array_filter($all, fn (PaymentLink $l) => $l->id === $appointment->payment_link_id);
        [$left, $returned, $payments] = ['0.00', '0.00', []];
        foreach ([...$balance, ...$deposit] as $payment) {
            $amount = Decimal::of($payment->paid_amount ?? $payment->amount);
            if ($payment->status === 'paid') {
                $left = Decimal::add($left, $amount);
                $returned = Decimal::add($returned, Decimal::of($payment->refunded_amount ?? '0'));
                $payments[] = $payment;
            } else {
                $returned = Decimal::add($returned, $amount);
            }
        }
        $total = Decimal::add($left, $returned);

        return ['total' => $total, 'returned' => $returned, 'left' => $left, 'due' => $appointment->payment_status === 'refund_due' ? self::owed($appointment, $total, $left) : '0.00', 'payments' => $payments];
    }

    /**
     * Reparte un valor entre esos pagos, en su orden: el primero hasta donde alcance y después el siguiente.
     *
     * @param  list<PaymentLink>  $payments
     * @return list<array{payment: PaymentLink, amount: string}>
     */
    public static function split(array $payments, string $amount): array
    {
        $out = [];
        foreach ($payments as $payment) {
            if ((float) $amount <= 0) {
                break;
            }
            $here = Decimal::of($payment->paid_amount ?? $payment->amount);
            $here = (float) $amount < (float) $here ? $amount : $here;
            $out[] = ['payment' => $payment, 'amount' => $here];
            $amount = Decimal::sub($amount, $here);
        }

        return $out;
    }

    /**
     * En qué queda el pago de una cita cuando ya no se le debe nada: `paid` si el que la reservó sigue recibido, por lo que se quedó el negocio
     * (igual que con una devolución a medias de la pasarela, 0.84.0); si ya se devolvió, o no queda nada, `refunded`.
     */
    public static function closed(Appointment $appointment, string $left): string
    {
        return (float) $left > 0 && BalanceBook::deposit($appointment)?->status === 'paid' ? 'paid' : 'refunded';
    }

    /** ¿Se le devuelve si el cliente cancela ahora? */
    public static function onCancel(Appointment $appointment, ?BookingService $service): bool
    {
        $hours = $service?->refund_hours;

        return self::paid($appointment) && $hours !== null
            && CarbonImmutable::instance($appointment->starts_at)->subHours($hours)->greaterThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * Lo que se le dice al cliente del pago de una cita que ya se canceló; null si no había pagado. Si se le devuelve o se le devolvió una
     * parte (0.85.0), cuánto de cuánto: nunca «no se devuelve» ni una cifra que no va a salir.
     */
    public static function told(Appointment $appointment, ?BookingService $service): ?string
    {
        $hours = $service?->refund_hours;
        [$back, $left, $due] = self::figures($appointment);
        $total = Decimal::add($back, $left);
        $money = fn (string $amount): string => OrderActions::money($amount, (string) $appointment->currency);
        $owes = $appointment->payment_status === 'refund_due' && (float) $due > 0;

        $told = match (true) {
            $owes && (float) $due < (float) $left => (float) $back > 0
                ? __('Te devolvemos :amount de :total: ya salieron :back y faltan :due.', ['amount' => $money(Decimal::add($back, $due)), 'total' => $money($total), 'back' => $money($back), 'due' => $money($due)])
                : __('Te devolvemos :amount de :total; el equipo te confirma cuando salga.', ['amount' => $money($due), 'total' => $money($total)]),
            $owes => ((float) $back > 0 ? __('Ya te devolvimos :amount.', ['amount' => $money($back)]).' ' : '')
                .__('Te devolvemos :amount; el equipo te confirma cuando salga.', ['amount' => $money($due)]),
            ! in_array($appointment->payment_status, ['paid', 'refund_due', 'refunded'], true) => null,
            (float) $back > 0 && (float) $left > 0 => __('Te devolvimos :amount de :total.', ['amount' => $money($back), 'total' => $money($total)]),
            ! self::paid($appointment) => __('Te devolvimos :amount.', ['amount' => $money($back)]),
            $hours !== null && $hours > 0 && ! self::onCancel($appointment, $service) => trans_choice('{1} Como faltaba menos de :count hora, el pago no se devuelve.|[2,*] Como faltaban menos de :count horas, el pago no se devuelve.', $hours, ['count' => $hours]),
            default => __('El pago no se devuelve.'),
        };

        return is_string($told) ? $told : null;
    }
}
