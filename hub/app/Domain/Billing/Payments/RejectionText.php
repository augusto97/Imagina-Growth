<?php

declare(strict_types=1);

namespace App\Domain\Billing\Payments;

/**
 * Por qué el banco rechazó un pago, para decírselo a quien paga (0.74.1). Nunca habla de fraude: quien paga no lo decide y
 * no le sirve para resolverlo.
 */
final class RejectionText
{
    /** @param string|null $detail el `status_detail` de Mercado Pago */
    public static function for(?string $detail): ?string
    {
        $text = match (true) {
            $detail === null => null,
            $detail === 'cc_rejected_insufficient_amount' => __('no tenía cupo o saldo suficiente'),
            $detail === 'cc_rejected_bad_filled_card_number' => __('el número de la tarjeta no es correcto'),
            $detail === 'cc_rejected_bad_filled_security_code' => __('el código de seguridad no es correcto'),
            $detail === 'cc_rejected_bad_filled_date' => __('la fecha de vencimiento no es correcta'),
            $detail === 'cc_rejected_bad_filled_other' => __('los datos de la tarjeta no son correctos'),
            $detail === 'cc_rejected_call_for_authorize' => __('el banco pide que autorices el pago: llámalo o hazlo en su aplicación'),
            $detail === 'cc_rejected_card_disabled' => __('la tarjeta está desactivada: actívala con tu banco'),
            $detail === 'cc_rejected_duplicated_payment' => __('ya habías hecho un pago igual hace poco'),
            $detail === 'cc_rejected_invalid_installments' => __('la tarjeta no permite esas cuotas'),
            $detail === 'cc_rejected_max_attempts' => __('la tarjeta llegó al límite de intentos'),
            $detail === 'cc_rejected_high_risk', $detail === 'cc_rejected_blacklist' => __('no pasó la revisión de seguridad'),
            str_starts_with($detail, 'cc_rejected') => __('el banco no lo aprobó'),
            default => null,
        };

        return is_string($text) ? $text : null;
    }
}
