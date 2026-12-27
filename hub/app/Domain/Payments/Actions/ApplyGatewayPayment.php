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
 * 0.84.0: si devolvieron solo una parte (de un pago que sigue aprobado, o uno de los dos medios), el enlace sigue pagado por lo que
 * queda (`ReversePaymentLink::partly`); solo se deshace cuando ya no queda nada.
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
        if ($link->forAppointment() && ! in_array($link->status, ['paid', 'refunded'], true) && in_array($payment->status, ['pending', 'rejected'], true)) {
            $link->forceFill(['processing_at' => $payment->status === 'pending' ? ($link->processing_at ?? now()) : null])->save();
        }
        // Un enlace devuelto no vuelve a contar con un aviso viejo de su pago aprobado.
        if ($link->status === 'refunded' || (! $payment->approved() && ! $payment->reversed())) {
            return $link;
        }
        if ($link->status === 'paid') {
            $this->again($account, $link, $payment);
        } elseif ($payment->approved()) {
            $this->first($account, $link, $payment);
        } elseif ($link->review_reason !== null) {
            $this->afterRefund($link, $this->sum($account, $link, without: $payment->id)[1]);
        }

        return $link;
    }

    /** Un pago aprobado de un enlace que todavía no está pagado. */
    private function first(PaymentAccount $account, PaymentLink $link, GatewayPayment $payment): void
    {
        // Si cubre el enlace se mira por lo que pagó; lo que ya le devolvieron se descuenta después (0.84.0).
        [$paid, $left] = [Decimal::of($payment->amount), $payment->left()];
        if (self::short($link, $paid)) {
            // Dos medios de pago: cada parte es un pago aprobado con el mismo enlace; cuenta la suma.
            [$paid, $left] = $this->sum($account, $link, $payment);
        }
        if (self::short($link, $paid)) {
            $this->shortage->handle($link, $payment, $left);
            if ($payment->partlyRefunded()) {
                $this->afterRefund($link, $left);
            }

            return;
        }
        $this->settle->handle($link, $payment, $paid);
        $link->refresh();
        if ((float) $left < (float) $paid) {
            $this->reverse->partly($link, $left, $payment);
        }
    }

    /** Un enlace que ya estaba pagado: devolvieron todo o una parte, o entró otro pago. */
    private function again(PaymentAccount $account, PaymentLink $link, GatewayPayment $payment): void
    {
        $back = $payment->reversed() || $payment->partlyRefunded();
        $other = $payment->approved() && $payment->id !== $link->provider_payment_id;
        if (! $back && ! $other) {
            return;
        }
        if ($link->provider === PaymentLink::BANK) {
            // Ya se había pagado por transferencia (0.96.0): lo de la pasarela es otro pago, y devolverlo no quita el del banco.
            if ($payment->approved() && ! $payment->partlyRefunded()) {
                $this->duplicate->forLink($link, $payment);
            } elseif ($payment->reversed() && $link->review_reason === 'duplicate' && $link->counts_in !== null) {
                $link->forceFill(['review_reason' => null])->save();
            }

            return;
        }
        $left = $this->sum($account, $link, $payment->approved() ? $payment : null, $payment->reversed() ? $payment->id : null)[1];
        if ($back) {
            (float) $left > 0 ? $this->reverse->partly($link, $left, $payment) : $this->reverse->handle($link, $payment);
            $link->refresh();
            $this->afterRefund($link, $left);
        }
        // Dos medios de pago son dos pagos y no es repetido: solo si juntos superan el valor.
        if ($other && self::exceeds($link, $left)) {
            $this->duplicate->forLink($link, $payment);
        }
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
     * Los pagos aprobados del enlace en la pasarela, en su moneda: con `$with` aunque la búsqueda todavía no lo traiga y sin el pago
     * `$without` (el que se acaba de devolver, aunque la búsqueda aún lo muestre aprobado).
     *
     * @return array{0: string, 1: string} lo que pagó y lo que queda sin las partes devueltas (0.84.0)
     */
    private function sum(PaymentAccount $account, PaymentLink $link, ?GatewayPayment $with = null, ?string $without = null): array
    {
        $parts = [];
        foreach ($this->gateways->for($account->provider)->approvedPayments($account, $link) as $part) {
            if (strtoupper($part->currency) === strtoupper($link->currency)) {
                $parts[$part->id] = $part;
            }
        }
        if ($with !== null) {
            $parts[$with->id] = $with;
        }
        if ($without !== null) {
            unset($parts[$without]);
        }
        [$paid, $left] = ['0.00', '0.00'];
        foreach ($parts as $part) {
            try {
                [$paid, $left] = [Decimal::add($paid, Decimal::of($part->amount)), Decimal::add($left, $part->left())];
            } catch (MathException) {
                continue;
            }
        }

        return [$paid, $left];
    }

    /**
     * Devolvieron en la pasarela lo que estaba por revisar (0.81.0): el pago por menos o el repetido. Lo que sobra del saldo de una cita
     * (`received_amount`) y lo que no cuenta en ninguna parte siguen por revisar hasta que se devuelvan del todo.
     */
    private function afterRefund(PaymentLink $link, string $left): void
    {
        if ($link->review_reason === 'short') {
            $link->forceFill((float) $left > 0 ? ['received_amount' => $left] : ['received_amount' => null, 'review_reason' => null])->save();
        } elseif ($link->review_reason === 'duplicate' && $link->counts_in !== null && $link->received_amount === null && ! self::exceeds($link, $left)) {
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
