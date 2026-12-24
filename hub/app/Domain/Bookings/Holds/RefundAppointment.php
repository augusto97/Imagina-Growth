<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * «Ya la devolví» de una cita que no se va a atender, con cuánto se devolvió (0.85.0, docs/diseno/anticipos-citas.md §5.4): lo que se acordó al
 * cancelarla, todo, otra parte o nada más de lo que ya salió. El dinero lo devuelve una persona, por donde entró: aquí solo se anota y
 * **nunca** se le pide a la pasarela.
 *
 * - Sale primero de los pagos del saldo, del último al primero, y de último del que reservó la cita. El que se devuelve entero queda
 *   `refunded`; el que se devuelve a medias sigue `paid` por lo que se quedó el negocio (`ReversePaymentLink::part`), que es lo que siguen
 *   sumando las ventas, el lead y «Cobros».
 * - La cita deja de estar «por devolver»: queda `refunded` si no queda nada, o `paid` con lo devuelto en `refunded_amount`, igual que con una
 *   devolución a medias que avisa la pasarela (0.84.0). Si el pago que la reservó ya se devolvió y queda algo del saldo, también es `refunded`.
 * - Se descuenta una vez. `expected` es lo que quedaba cuando la persona la abrió: si ya bajó justo en lo que anota (doble toque, otra
 *   persona o el aviso de la pasarela), solo se cierra; si cambió de otra forma, no se guarda nada y se le dice en qué va. Sin `expected`,
 *   una segunda parte tampoco se guarda: no se sabría si es otra o la misma.
 */
final class RefundAppointment
{
    public function __construct(private readonly BalanceBook $book, private readonly ReversePaymentLink $reverse, private readonly RecordAuditLog $audit) {}

    /**
     * @param  string|null  $amount  cuánto le devolvió ahora; null: lo que había que devolverle, que es lo acordado o todo lo que queda
     * @param  string|null  $expected  lo que quedaba por devolver cuando la persona la abrió; null: no lo dijo
     * @param  bool  $keep  no le devuelve más: el negocio se queda con lo que queda
     *
     * @throws BookingBusy alguien más la está cambiando y no terminó a tiempo: no se guardó nada
     * @throws InvalidArgumentException eso no se puede anotar, con el motivo para la persona
     * @throws ValidationException el valor pasa de lo que queda
     */
    public function handle(Workspace $ws, Appointment $a, ?string $amount, ?string $expected, bool $keep, string $userId): void
    {
        try {
            // La transacción va por fuera: lo que sale al confirmarla (el aviso a la agenda de cada cobro) encuentra el candado suelto.
            DB::transaction(fn () => AgendaLock::hold($a->id, fn () => $this->mark($ws, $a, $amount, $expected, $keep, $userId)), 3);
        } catch (LockTimeoutException) {
            throw new BookingBusy(__('Hay varias reservas a la vez. Inténtalo de nuevo.')); // el candado de un cobro
        }
    }

    private function mark(Workspace $ws, Appointment $a, ?string $amount, ?string $expected, bool $keep, string $userId): void
    {
        [$take, $total] = ['0.00', '0.00'];
        $marked = $this->book->update($ws, $a, function () use ($a, $amount, $expected, $keep, $userId, &$take, &$total): bool {
            $tally = self::open($a, $expected);
            $take = $keep ? self::nothingMore($a, $tally, $expected) : self::toTake($a, $tally, $amount, $expected);
            $total = Decimal::add($tally['returned'], $take);
            $whole = $this->take($tally['payments'], $take, $userId);
            $left = Decimal::sub($tally['left'], $take);
            $status = RefundPolicy::closed($a, $left);
            if ((float) $take <= 0 && $status === $a->payment_status) {
                return false; // ya estaba anotado y cerrado
            }
            if ($status === 'paid' && $a->status === 'completed' && $a->hasDeposit()) {
                $a->balance_waived = Decimal::add($a->balance_waived, $whole); // ya se atendió: lo que se le devolvió no se le cobra otra vez
            }
            $a->payment_status = $status;

            return true;
        });
        if (! $marked) {
            return;
        }
        $tally = RefundPolicy::tally($a);
        if (! Decimal::equals($tally['returned'], $total)) {
            throw self::raced(); // un aviso de la pasarela entró en la mitad: se deshace todo
        }
        $this->audit->handle('appointment.refunded', $a, ['amount' => (float) $take > 0 ? $take : $total, 'currency' => $a->currency]
            + ((float) $tally['left'] > 0 ? ['kept' => $tally['left']] : []), $ws->id, null, $userId);
    }

    /**
     * La cuenta de una cita a la que se le puede anotar una devolución.
     *
     * @return array{total: string, returned: string, left: string, due: string, payments: list<PaymentLink>}
     */
    private static function open(Appointment $a, ?string $expected): array
    {
        $paid = in_array($a->payment_status, ['paid', 'refund_due'], true);
        if ($paid && $a->isActive()) {
            throw new InvalidArgumentException(__('Primero cancela la cita.'));
        }
        $tally = $paid || $a->payment_status === 'refunded' ? RefundPolicy::tally($a) : null;
        // Ya no queda nada: a quien la tenía abierta desde antes se le responde según lo que marcó; a los demás, que no hay nada que devolver.
        if ($tally === null || (! $paid && (float) $tally['left'] <= 0 && $expected === null)) {
            throw self::nothingDue();
        }
        if ((float) $tally['total'] <= 0) {
            throw new InvalidArgumentException(__('No encontramos ese pago.'));
        }

        return $tally;
    }

    /**
     * Cuánto hay que descontar ahora; «0.00» si ya estaba anotado.
     *
     * @param  array{total: string, returned: string, left: string, due: string, payments: list<PaymentLink>}  $tally
     */
    private static function toTake(Appointment $a, array $tally, ?string $amount, ?string $expected): string
    {
        $left = $tally['left'];
        // Lo que veía al marcarla. Sin decirlo, es lo que queda ahora, y una parte es de una cita a la que no se le ha devuelto nada.
        $seen = $expected ?? ($amount === null ? $left : $tally['total']);
        $asked = $amount ?? RefundPolicy::owed($a, $tally['total'], $seen);
        if (Decimal::equals($left, $seen)) {
            if ($amount === null && $a->refund_agreed !== null && $a->payment_status !== 'refund_due') {
                throw self::nothingDue(); // ya se cerró con lo acordado: para anotar más hay que decir cuánto
            }
            if ((float) $asked > (float) $left) {
                throw ValidationException::withMessages(['amount' => __('Lo más que puedes anotar es :max: es lo que queda de lo que pagó.', ['max' => self::money($a, $left)])]);
            }

            return $asked;
        }
        if (Decimal::equals($left, Decimal::sub($seen, $asked))) {
            return '0.00';
        }

        throw self::changed($a, $tally);
    }

    /**
     * «No le devuelvo más»: solo se cierra, y solo si ya se le devolvió algo.
     *
     * @param  array{total: string, returned: string, left: string, due: string, payments: list<PaymentLink>}  $tally
     */
    private static function nothingMore(Appointment $a, array $tally, ?string $expected): string
    {
        if ((float) $tally['returned'] <= 0) {
            throw new InvalidArgumentException(__('Todavía no se le ha devuelto nada: anota cuánto le devolviste.'));
        }
        if ($expected !== null && ! Decimal::equals($tally['left'], $expected)) {
            throw self::changed($a, $tally);
        }

        return '0.00';
    }

    /**
     * Lo descuenta de sus pagos, del último al primero.
     *
     * @param  list<PaymentLink>  $payments  en el orden en que sale el dinero (`RefundPolicy::tally`)
     * @return string lo que salió de pagos del saldo que se devolvieron enteros
     */
    private function take(array $payments, string $amount, string $userId): string
    {
        $whole = '0.00';
        foreach (RefundPolicy::split($payments, $amount) as ['payment' => $payment, 'amount' => $here]) {
            if (Decimal::equals($here, Decimal::of($payment->paid_amount ?? $payment->amount))) {
                $done = $this->reverse->byTeam($payment, $userId);
                $whole = $payment->balance_for !== null ? Decimal::add($whole, $here) : $whole;
            } else {
                self::clearExtra($payment);
                $done = $this->reverse->part($payment, $here, $userId);
            }
            if (! $done) {
                throw self::raced();
            }
        }

        return $whole;
    }

    /**
     * Un pago del saldo que llegó con de más: `BalanceBook` da por devuelto primero lo que sobraba, y lo de la cita no bajaría. Así que
     * primero se arregla aquello; si el equipo ya lo revisó en «Cobros», deja de estar pendiente.
     */
    private static function clearExtra(PaymentLink $payment): void
    {
        if ($payment->balance_for === null || $payment->received_amount === null) {
            return;
        }
        if ($payment->review_reason === 'duplicate') {
            throw new InvalidArgumentException(__('Uno de sus pagos llegó con :extra de más, que se devuelven aparte. Devuélveselos, márcalo como revisado en «Cobros» y vuelve a anotar lo de la cita.', [
                'extra' => OrderActions::money(Decimal::sub(Decimal::of($payment->received_amount), $payment->counted()), $payment->currency),
            ]));
        }
        $payment->forceFill(['received_amount' => null])->save();
    }

    /** @param array{total: string, returned: string, left: string, due: string, payments: list<PaymentLink>} $tally */
    private static function changed(Appointment $a, array $tally): InvalidArgumentException
    {
        $values = ['back' => self::money($a, $tally['returned']), 'left' => self::money($a, $tally['left'])];

        return new InvalidArgumentException(match (true) {
            (float) $tally['left'] <= 0 => __('Esta cita cambió mientras la mirabas: ya se le devolvió todo, :back.', $values),
            (float) $tally['returned'] <= 0 => __('Esta cita cambió mientras la mirabas: lo que pagó ahora son :left. Revísala antes de marcarla.', $values),
            default => __('Esta cita cambió mientras la mirabas: ya se le devolvieron :back y quedan :left. Revísala antes de marcarla otra vez.', $values),
        });
    }

    private static function nothingDue(): InvalidArgumentException
    {
        return new InvalidArgumentException(__('Esa cita no tiene un pago por devolver.'));
    }

    private static function raced(): InvalidArgumentException
    {
        return new InvalidArgumentException(__('El cobro cambió mientras tanto. Inténtalo de nuevo.'));
    }

    private static function money(Appointment $a, string $amount): string
    {
        return OrderActions::money($amount, (string) $a->currency);
    }
}
