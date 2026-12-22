<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;

/**
 * Le pregunta a la pasarela por el pago de un enlace, por si el aviso se perdió (0.51.0). Lo usan `igr:payments:check` y,
 * antes de soltar una hora apartada, `igr:bookings:holds` (0.79.0). En el enlace de una cita también mira si hay un pago en
 * proceso (`processing_at`).
 */
final class CheckPaymentLink
{
    public function __construct(private readonly Gateways $gateways, private readonly ApplyGatewayPayment $apply) {}

    /**
     * @param  PaymentAccount|null  $account  la de su cuenta; null: la busca
     * @return bool si quedó pagado
     *
     * @throws PaymentGatewayException la pasarela no responde
     */
    public function handle(PaymentLink $link, ?PaymentAccount $account = null): bool
    {
        $link->forceFill(['checked_at' => now()])->save();
        $account ??= PaymentAccount::query()->find($link->payment_account_id);
        if ($account === null || ! $account->isActive() || $link->external_id === null) {
            return false;
        }
        $gateway = $this->gateways->for($account->provider);
        $payment = $gateway->find($account, $link);
        if ($payment !== null && $this->apply->handle($account, $payment)?->status === 'paid') {
            return true;
        }
        if ($link->booking_id !== null) {
            $processing = $gateway->processing($account, $link);
            if ($processing !== ($link->processing_at !== null)) {
                $link->forceFill(['processing_at' => $processing ? now() : null])->save();
            }
        }

        return false;
    }
}
