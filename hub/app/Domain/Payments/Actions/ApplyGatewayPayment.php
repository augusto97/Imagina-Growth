<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use App\Support\Money\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * Lleva un pago consultado en la pasarela a su enlace (0.51.0): el enlace es de esa cuenta (por el id público en
 * `reference` o por el id del enlace en la pasarela) y la moneda coincide; si está aprobado, `SettlePaymentLink`.
 * Corre con el espacio de trabajo de la cuenta activo.
 *
 * 0.67.0 (auditoría C7): el monto aprobado tiene que cubrir el del enlace (con 1 unidad de margen por el redondeo de la
 * pasarela). Un pago menor no marca el enlace pagado ni gana el lead: `ReportShortPayment` le avisa al equipo cuánto llegó
 * y cuánto falta, y el enlace queda «por revisar» en «Cobros» (0.81.0).
 *
 * 0.69.9: un pago aprobado que no alcanza se suma con los demás pagos aprobados del mismo enlace
 * (`PaymentGateway::approvedPayments`: Mercado Pago con dos medios de pago) antes de decidir. Un pago devuelto
 * (`reversed`: reembolso, contracargo o anulación) deshace el enlace pagado (`ReversePaymentLink`) si lo que sigue
 * aprobado en la pasarela, sin ese pago, ya no cubre el enlace (devolver un pago repetido no lo deshace). Un enlace
 * devuelto (`refunded`) no se vuelve a marcar pagado.
 *
 * 0.79.0: otro pago aprobado de un enlace que ya estaba pagado, si lo aprobado en la pasarela supera su valor, es un pago
 * repetido (`ReportDuplicatePayment`): no suma otra venta y el equipo sabe cuál devolver. En el enlace de una cita, un pago en
 * proceso (un PSE) queda anotado en `processing_at` para guardarle la hora un poco más; si lo rechazan, se quita. También en el de
 * un paquete (0.83.0), para no venderlo dos veces.
 */
final class ApplyGatewayPayment
{
    /** Margen por el redondeo de la pasarela (Mercado Pago cobra los pesos colombianos sin centavos). */
    public const TOLERANCE = '1.00';

    public function __construct(
        private readonly SettlePaymentLink $settle,
        private readonly ReversePaymentLink $reverse,
        private readonly Gateways $gateways,
        private readonly ReportDuplicatePayment $duplicate,
        private readonly ReportShortPayment $shortage,
    ) {}

    /**
     * @return PaymentLink|null el enlace del pago (pagado ahora o antes), o null si no es de un enlace de esta cuenta
     *
     * @throws PaymentGatewayException si hay que sumar o revisar los pagos en la pasarela y no responde
     */
    public function handle(PaymentAccount $account, GatewayPayment $payment): ?PaymentLink
    {
        $link = self::linkOf($account, $payment);
        if ($link === null || strtoupper($payment->currency) !== strtoupper($link->currency)) {
            return null;
        }
        if ($payment->reversed()) {
            if ($link->status !== 'paid' && $link->review_reason === null) {
                return $link;
            }
            $left = $this->approvedTotal($account, $link, null, $payment->id);
            if ($link->status === 'paid' && self::short($link, $left)) {
                $this->reverse->handle($link, $payment);
                $link->refresh();
            } else {
                $this->afterRefund($link, $left);
            }

            return $link;
        }
        if ($link->forAppointment() && ! in_array($link->status, ['paid', 'refunded'], true) && in_array($payment->status, ['pending', 'rejected'], true)) {
            $link->forceFill(['processing_at' => $payment->status === 'pending' ? ($link->processing_at ?? now()) : null])->save();
        }
        if ($payment->approved() && $link->status === 'paid' && $payment->id !== $link->provider_payment_id) {
            // Dos medios de pago son dos pagos y no es repetido: solo si juntos superan el valor.
            if (self::exceeds($link, $this->approvedTotal($account, $link, $payment))) {
                $this->duplicate->forLink($link, $payment);
            }

            return $link;
        }
        // Un enlace devuelto no vuelve a contar con un aviso viejo de su pago aprobado.
        if (! $payment->approved() || in_array($link->status, ['paid', 'refunded'], true)) {
            return $link;
        }
        $total = Decimal::of($payment->amount);
        if (self::short($link, $total)) {
            // Dos medios de pago: cada parte es un pago aprobado con el mismo enlace; cuenta la suma.
            $total = $this->approvedTotal($account, $link, $payment);
            if (self::short($link, $total)) {
                $this->shortage->handle($link, $payment, $total);

                return $link;
            }
        }
        $this->settle->handle($link, $payment, $total);
        $link->refresh();

        return $link;
    }

    /** Si lo aprobado no alcanza el monto del enlace. */
    public static function short(PaymentLink $link, string $amount): bool
    {
        try {
            $paid = BigDecimal::of(Decimal::of($amount));
        } catch (MathException) {
            return true;
        }

        return $paid->plus(BigDecimal::of(self::TOLERANCE))->isLessThan(BigDecimal::of(Decimal::of((string) $link->amount)));
    }

    /** Si lo aprobado pasa el monto del enlace (con el mismo margen por el redondeo). */
    private static function exceeds(PaymentLink $link, string $amount): bool
    {
        return BigDecimal::of(Decimal::of($amount))->isGreaterThan(BigDecimal::of(Decimal::of((string) $link->amount))->plus(BigDecimal::of(self::TOLERANCE)));
    }

    /**
     * La suma de los pagos aprobados del enlace en la pasarela, en su moneda: con `$with` aunque la búsqueda todavía no lo
     * traiga y sin el pago `$without` (el que se acaba de devolver, aunque la búsqueda aún lo muestre aprobado).
     */
    private function approvedTotal(PaymentAccount $account, PaymentLink $link, ?GatewayPayment $with = null, ?string $without = null): string
    {
        $amounts = [];
        foreach ($this->gateways->for($account->provider)->approvedPayments($account, $link) as $part) {
            if (strtoupper($part->currency) === strtoupper($link->currency)) {
                $amounts[$part->id] = $part->amount;
            }
        }
        if ($with !== null) {
            $amounts[$with->id] = $with->amount;
        }
        if ($without !== null) {
            unset($amounts[$without]);
        }
        $sum = BigDecimal::zero();
        foreach ($amounts as $amount) {
            try {
                $sum = $sum->plus(BigDecimal::of(Decimal::of($amount)));
            } catch (MathException) {
                continue;
            }
        }

        return Decimal::of((string) $sum);
    }

    /** Devolvieron en la pasarela lo que estaba por revisar (0.81.0): el pago por menos o el repetido. */
    private function afterRefund(PaymentLink $link, string $left): void
    {
        if ($link->review_reason === 'short') {
            $link->forceFill((float) $left > 0 ? ['received_amount' => $left] : ['received_amount' => null, 'review_reason' => null])->save();
        } elseif ($link->review_reason === 'duplicate' && ! self::exceeds($link, $left)) {
            $link->forceFill(['review_reason' => null])->save();
        }
    }

    public static function linkOf(PaymentAccount $account, GatewayPayment $payment): ?PaymentLink
    {
        $query = PaymentLink::query()->where('payment_account_id', $account->id);
        if ($payment->reference !== null && str_starts_with($payment->reference, PaymentLink::ID_PREFIX.'_')) {
            $link = PaymentLink::findByPublicId($payment->reference);

            return $link !== null && $link->payment_account_id === $account->id ? $link : null;
        }
        if ($payment->linkExternalId !== null && $payment->linkExternalId !== '') {
            return $query->where('external_id', $payment->linkExternalId)->first();
        }

        return null;
    }
}
