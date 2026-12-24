<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Payments\Actions\ApplyGatewayPayment;
use App\Domain\Payments\Actions\ReportDuplicatePayment;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Lo que falta por cobrar de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §5.3). Es lo
 * único que escribe `balance_due`, `balance_paid` y `balance_waived`, y nunca suma a ciegas: vuelve a hacer la cuenta desde los
 * cobros del saldo que están pagados, así que repetirla no cambia nada.
 *
 * - Lo que pasa de lo que se debía no cuenta (`counts_in` null o solo la parte que sí): queda por revisar y se avisa para
 *   devolverlo. Primero cuenta lo que se pagó en el negocio: lo de la pasarela es lo que se puede devolver.
 * - Devolverle una parte de un pago (0.84.0) no la vuelve a dejar debiendo: ese pago cubre lo mismo y `refunded_amount` dice cuánto se
 *   le devolvió, para no devolvérselo otra vez si se cancela. Si a ese pago le sobraba algo, lo devuelto sale primero de ahí.
 * - Una cita cancelada, a la que no llegó o cuyo anticipo se devolvió no debe nada. Lo que ya había pagado del saldo se queda
 *   en `balance_paid`, que es lo que hay que devolver junto con el anticipo.
 */
final class BalanceBook
{
    /** Días después de la cita en los que el cliente todavía puede pagar lo que falta. */
    public const PAYABLE_DAYS = 30;

    public function __construct(private readonly ReportDuplicatePayment $duplicate, private readonly RecordAuditLog $audit) {}

    /** ¿Se le puede cobrar lo que falta? Sigue en pie o ya se cumplió, y su anticipo no se devolvió. */
    public static function chargeable(Appointment $a): bool
    {
        return $a->hasDeposit() && $a->payment_status === 'paid' && ($a->isActive() || $a->status === 'completed');
    }

    /** ¿El cliente puede pagar lo que falta desde su página o el chat? Hasta `PAYABLE_DAYS` días después de la cita. */
    public static function payable(Appointment $a): bool
    {
        return self::chargeable($a) && (float) $a->balance_due > 0
            && CarbonImmutable::instance($a->ends_at)->addDays(self::PAYABLE_DAYS)->isFuture();
    }

    /** Lo que falta según la cita, sin volver a leer los pagos: para la que acaba de nacer. */
    public static function owed(Appointment $a): string
    {
        return $a->hasDeposit() ? self::atLeastZero(Decimal::sub(self::debt($a), Decimal::of($a->balance_paid))) : '0.00';
    }

    /**
     * Lo que falta contando también un pago que acaba de entrar y que la cita todavía no anotó (`ApplyBalancePayment` va en la
     * cola): es lo que se le dice a quien acaba de pagar. «0.00» si no debe nada o ya no se le cobra.
     */
    public static function left(Appointment $a): string
    {
        if (! self::chargeable($a)) {
            return '0.00';
        }
        $left = self::debt($a);
        foreach (PaymentLink::query()->where('balance_for', $a->id)->where('status', 'paid')->get() as $row) {
            $left = Decimal::sub($left, self::worth($row));
        }

        return self::atLeastZero($left);
    }

    /** ¿Esa cita todavía debe algo? Bloquea su fila hasta que termine la transacción de quien pregunta. */
    public static function owes(string $appointmentId): bool
    {
        $appointment = Appointment::query()->lockForUpdate()->find($appointmentId);

        return $appointment !== null && self::chargeable($appointment) && (float) $appointment->balance_due > 0;
    }

    /** El lead donde contó el anticipo de esa cita: el saldo va al mismo. Null: el anticipo contó aparte, y el saldo también. */
    public static function leadOf(string $appointmentId): ?Lead
    {
        $deposit = self::deposit(Appointment::query()->find($appointmentId));

        return $deposit?->counts_in === 'lead' && $deposit->lead_id !== null ? Lead::query()->find($deposit->lead_id) : null;
    }

    /** El pago con el que se reservó. */
    public static function deposit(?Appointment $a): ?PaymentLink
    {
        return $a?->payment_link_id !== null ? PaymentLink::query()->find($a->payment_link_id) : null;
    }

    /** El enlace vigente del saldo; null si no hay. Con `processing_at`, su pago está en camino. */
    public static function live(Appointment $a): ?PaymentLink
    {
        return PaymentLink::query()->where('balance_for', $a->id)->where('status', 'pending')->whereNotNull('url')
            ->where(fn ($q) => $q->where('expires_at', '>', now())->orWhereNotNull('processing_at'))
            ->orderByRaw('processing_at IS NULL')->orderByDesc('id')->first();
    }

    /**
     * Cambia la cita (si se pide) y deja su saldo al día, todo junto: con su fila bloqueada, para que un pago que entra a la vez
     * espere. Deja en `$a` lo que quedó guardado.
     *
     * @param  (Closure(): bool)|null  $change  lo que cambia en `$a`, ya releída; false: ya no había nada que cambiar
     * @return bool false si `$change` no cambió nada o la cita ya no existe
     */
    public function update(Workspace $ws, Appointment $a, ?Closure $change = null): bool
    {
        [$changed, $over] = DB::transaction(function () use ($a, $change): array {
            $fresh = Appointment::query()->lockForUpdate()->find($a->id);
            if ($fresh === null) {
                return [false, []];
            }
            $a->setRawAttributes($fresh->getAttributes(), true);
            if ($change !== null && ! $change()) {
                return [false, []];
            }
            $over = $this->recount($a);
            $a->refunded_amount = self::partlyBack($a);
            $a->save();

            return [true, $over];
        }, 3);
        foreach ($over as [$link, $amount]) {
            $this->duplicate->forBalance($link, $amount, cancelled: in_array($a->status, ['cancelled', 'no_show'], true) || $a->payment_status !== 'paid');
        }

        return $changed;
    }

    /**
     * La cuenta, sin guardar la cita. Quien llama ya tiene su fila bloqueada.
     *
     * @return list<array{0: PaymentLink, 1: string}> los pagos que pasaron de lo que se debía y cuánto hay que devolver de cada uno
     */
    public function recount(Appointment $a): array
    {
        if (! $a->hasDeposit()) {
            return [];
        }
        $open = self::chargeable($a);
        $left = self::atLeastZero(self::debt($a));
        $rows = PaymentLink::query()->where('balance_for', $a->id)->where('status', 'paid')
            ->orderByRaw('provider = ? DESC', [PaymentLink::MANUAL])->orderBy('paid_at')->orderBy('id')->lockForUpdate()->get();
        $deposit = $rows->isNotEmpty() ? self::deposit($a) : null;
        $lead = $deposit?->counts_in === 'lead' && $deposit->lead_id !== null ? Lead::query()->find($deposit->lead_id) : null;
        $lead = $lead?->won_order_id === null ? $lead : null;
        $before = $lead !== null ? self::paidIn($lead) : '0.00';
        $paid = '0.00';
        $over = [];
        foreach ($rows as $row) {
            $counted = $row->counts_in !== null;
            [$entered, $back] = [self::entered($row), Decimal::of($row->refunded_amount ?? '0')];
            $worth = self::worth($row);
            $applied = ! $open && ! $counted ? '0.00' : ((float) $worth < (float) $left ? $worth : $left);
            $left = Decimal::sub($left, $applied);
            $paid = Decimal::add($paid, $applied);
            $extra = self::atLeastZero(Decimal::sub($entered, $applied));
            $gone = (float) $extra < (float) $back ? $extra : $back; // de lo devuelto, lo que sobraba
            [$entered, $back, $extra] = [Decimal::sub($entered, $gone), Decimal::sub($back, $gone), Decimal::sub($extra, $gone)];
            $tooMuch = (float) $extra > (float) ApplyGatewayPayment::TOLERANCE;
            $partly = $tooMuch && (float) $applied > 0;
            if (! $tooMuch && $row->review_reason === 'duplicate' && (! $counted || $row->received_amount !== null)) {
                $row->review_reason = null; // deshicieron el otro pago: este ya no sobra
            }
            $row->fill([
                'counts_in' => match (true) {
                    (float) $applied <= 0 => null, $counted => $row->counts_in, default => $lead !== null ? 'lead' : 'charge',
                },
                'paid_amount' => Decimal::sub($partly ? $applied : $entered, $back), 'received_amount' => $partly ? $entered : null,
                'refunded_amount' => (float) $back > 0 ? $back : null,
                'lead_id' => $lead !== null ? $lead->id : $row->lead_id,
            ])->save();
            if ($tooMuch) {
                $over[] = [$row, $extra];
            }
        }
        if ($lead !== null) {
            self::follow($lead, $before);
        }
        $a->forceFill(['balance_paid' => $paid, 'balance_due' => $open ? $left : '0.00']);
        $this->closeOthers($a);

        return $over;
    }

    /**
     * Si ya se devolvió todo lo de una cita «por devolver», el anticipo y el saldo, o la parte que se acordó al cancelarla (0.85.0), se cierra
     * sola: lo que quede es del negocio y sigue como venta. Con el saldo ya al día.
     *
     * @return bool si se cerró ahora
     */
    public function finishRefund(Workspace $ws, Appointment $a, ?string $userId): bool
    {
        $done = $this->update($ws, $a, function () use ($a): bool {
            $tally = $a->payment_status === 'refund_due' && self::deposit($a) !== null ? RefundPolicy::tally($a) : null;
            if ($tally === null || (float) $tally['due'] > 0 || (float) $tally['returned'] <= 0) {
                return false;
            }
            $a->payment_status = RefundPolicy::closed($a, $tally['left']);

            return true;
        });
        if ($done) {
            $kept = RefundPolicy::left($a);
            $this->audit->handle('appointment.refunded', $a, ['amount' => RefundPolicy::returned($a), 'currency' => $a->currency] + ((float) $kept > 0 ? ['kept' => $kept] : []), $ws->id, null, $userId);
        }

        return $done;
    }

    /** Lo que entró por ese pago, contando lo que se le devolvió a medias de lo que cubrió. */
    private static function entered(PaymentLink $row): string
    {
        return Decimal::of($row->received_amount ?? ($row->paid_amount !== null ? $row->counted() : $row->amount));
    }

    /** Lo que cubre. La pasarela puede cobrar unos centavos menos: ese enlace quedó pagado y cubre su valor completo. */
    private static function worth(PaymentLink $row): string
    {
        $entered = self::entered($row);
        $missing = (float) Decimal::sub(Decimal::of($row->amount), $entered);

        return $row->provider !== PaymentLink::MANUAL && $missing > 0 && $missing <= (float) ApplyGatewayPayment::TOLERANCE ? Decimal::of($row->amount) : $entered;
    }

    /** Lo que se devolvió a medias de los pagos de esa cita que siguen recibidos (0.84.0); null si nada. */
    private static function partlyBack(Appointment $a): ?string
    {
        $deposit = self::deposit($a);
        $sum = Decimal::of($deposit?->status === 'paid' ? ($deposit->refunded_amount ?? '0') : '0');
        if ($a->hasDeposit()) {
            $sum = Decimal::add($sum, Decimal::of((string) PaymentLink::query()->where('balance_for', $a->id)->where('status', 'paid')->sum('refunded_amount')));
        }

        return (float) $sum > 0 ? $sum : null;
    }

    /** Lo que vale la cita menos lo que pagó al reservar y lo que no se le va a cobrar. */
    private static function debt(Appointment $a): string
    {
        return Decimal::sub(Decimal::sub(Decimal::of($a->total), Decimal::of($a->price ?? '0')), Decimal::of($a->balance_waived));
    }

    private static function atLeastZero(string $amount): string
    {
        return (float) $amount > 0 ? $amount : '0.00';
    }

    /**
     * Los enlaces del saldo que siguen abiertos por un valor que ya no es: se cierran en la pasarela. Aquí solo se vencen, para
     * que `CheckPaymentLinksCommand` alcance a encontrar un pago que venía en camino. El que está en proceso no se toca.
     */
    private function closeOthers(Appointment $a): void
    {
        $links = PaymentLink::query()->where('balance_for', $a->id)->where('status', 'pending')->where('expires_at', '>', now())->whereNull('processing_at')->get();
        foreach ($links as $link) {
            if ((float) $a->balance_due <= 0 || Decimal::of($link->amount) !== Decimal::of($a->balance_due)) {
                $link->forceFill(['expires_at' => now()])->save();
                CancelLinkAtGateway::for($a->workspace_id, $link->id);
            }
        }
    }

    private static function paidIn(Lead $lead): string
    {
        return Decimal::of((string) PaymentLink::query()->where('lead_id', $lead->id)->where('status', 'paid')->where('counts_in', 'lead')->sum('paid_amount'));
    }

    /** El valor del lead sigue a lo pagado por sus cobros; uno mayor que puso el equipo no se toca. */
    private static function follow(Lead $lead, string $before): void
    {
        $now = self::paidIn($lead);
        $value = Decimal::of($lead->value_ws ?? '0');
        if ($now === $before || $value === $now || $lead->won_at === null || ($value !== $before && (float) $value > (float) $now)) {
            return;
        }
        $lead->forceFill(['value_ws' => $now])->save();
        LeadActivity::log($lead, 'value', 'system', ['value' => $now]);
    }
}
