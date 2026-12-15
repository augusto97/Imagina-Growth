<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;

/**
 * Lleva un pago consultado en la pasarela a su enlace (0.51.0): el enlace es de esa cuenta (por el id público en
 * `reference` o por el id del enlace en la pasarela) y la moneda coincide; si está aprobado, `SettlePaymentLink`.
 * Corre con el espacio de trabajo de la cuenta activo.
 */
final class ApplyGatewayPayment
{
    public function __construct(private readonly SettlePaymentLink $settle) {}

    /** @return PaymentLink|null el enlace del pago (pagado ahora o antes), o null si no es de un enlace de esta cuenta */
    public function handle(PaymentAccount $account, GatewayPayment $payment): ?PaymentLink
    {
        $link = self::linkOf($account, $payment);
        if ($link === null || strtoupper($payment->currency) !== strtoupper($link->currency)) {
            return null;
        }
        if ($payment->approved()) {
            $this->settle->handle($link, $payment);
            $link->refresh();
        }

        return $link;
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
