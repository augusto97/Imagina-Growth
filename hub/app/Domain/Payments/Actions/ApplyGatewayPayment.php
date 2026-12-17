<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Lleva un pago consultado en la pasarela a su enlace (0.51.0): el enlace es de esa cuenta (por el id público en
 * `reference` o por el id del enlace en la pasarela) y la moneda coincide; si está aprobado, `SettlePaymentLink`.
 * Corre con el espacio de trabajo de la cuenta activo.
 *
 * 0.67.0 (auditoría C7): el monto aprobado tiene que cubrir el del enlace (con 1 unidad de margen por el redondeo de la
 * pasarela). Un pago menor no marca el enlace pagado ni gana el lead: queda en la auditoría
 * (`payments.amount_mismatch`, una vez por pago) para que el equipo lo revise.
 */
final class ApplyGatewayPayment
{
    /** Margen por el redondeo de la pasarela (Mercado Pago cobra los pesos colombianos sin centavos). */
    public const TOLERANCE = '1.00';

    public function __construct(private readonly SettlePaymentLink $settle, private readonly RecordAuditLog $audit) {}

    /** @return PaymentLink|null el enlace del pago (pagado ahora o antes), o null si no es de un enlace de esta cuenta */
    public function handle(PaymentAccount $account, GatewayPayment $payment): ?PaymentLink
    {
        $link = self::linkOf($account, $payment);
        if ($link === null || strtoupper($payment->currency) !== strtoupper($link->currency)) {
            return null;
        }
        if ($payment->approved()) {
            if (self::short($link, $payment)) {
                $this->mismatch($account, $link, $payment);

                return $link;
            }
            $this->settle->handle($link, $payment);
            $link->refresh();
        }

        return $link;
    }

    /** Si lo aprobado no alcanza el monto del enlace. */
    public static function short(PaymentLink $link, GatewayPayment $payment): bool
    {
        try {
            $paid = BigDecimal::of(Decimal::of($payment->amount));
        } catch (MathException) {
            return true;
        }

        return $paid->plus(BigDecimal::of(self::TOLERANCE))->isLessThan(BigDecimal::of(Decimal::of((string) $link->amount)));
    }

    private function mismatch(PaymentAccount $account, PaymentLink $link, GatewayPayment $payment): void
    {
        if ($link->status === 'paid' || ! Cache::add(RedisKey::for($link->workspace_id, 'paylink:short:'.$link->id.':'.sha1($payment->id)), 1, now()->addDays(7))) {
            return;
        }
        $this->audit->handle('payments.amount_mismatch', $link, [
            'provider' => $account->provider, 'amount' => Decimal::of((string) $link->amount), 'paid' => Decimal::of($payment->amount), 'currency' => $link->currency,
        ], $link->workspace_id);
        Log::warning('igr.payments.amount_mismatch', ['workspace' => $link->workspace_id, 'link' => $link->id, 'provider' => $account->provider]);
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
