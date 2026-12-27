<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Actions;

use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Support\AutoConfirm;
use App\Domain\BankNotices\Support\BankPaymentRefused;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «No es de una venta» y «Es el mismo pago» (0.96.0): deja de estar por confirmar, sin borrarse. Se puede devolver.
 */
final class DismissBankPayment
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  BankPayment::NOT_SALE|BankPayment::REPEATED|string  $reason
     *
     * @throws BankPaymentRefused
     */
    public function handle(Workspace $workspace, BankPayment $payment, string $reason, string $userId): void
    {
        $proposed = $reason === BankPayment::NOT_SALE && PaymentMatcher::for($payment->workspace_id, $payment)->match($payment)->proposed() !== null;
        $this->move($payment, BankPayment::OPEN, ['state' => BankPayment::DISMISSED, 'reason' => $reason, 'resolved_by' => $userId, 'resolved_at' => now()]);
        $this->audit->handle('bank_payment.dismissed', $payment, ['payment' => $payment->publicId(), 'reason' => $reason], $payment->workspace_id, null, $userId);
        if ($proposed) {
            AutoConfirm::corrected($workspace, $payment, false); // la app había dicho de quién era
        }
    }

    /** @throws BankPaymentRefused */
    public function back(BankPayment $payment, string $userId): void
    {
        $this->move($payment, BankPayment::DISMISSED, ['state' => BankPayment::OPEN, 'reason' => null, 'resolved_by' => null, 'resolved_at' => null, 'maybe_same_as' => null]);
        $this->audit->handle('bank_payment.reopened', $payment, ['payment' => $payment->publicId()], $payment->workspace_id, null, $userId);
    }

    /**
     * Solo si nadie lo movió mientras tanto. Uno que se está confirmando ya tiene su lugar apartado.
     *
     * @param  array<string, mixed>  $to
     */
    private function move(BankPayment $payment, string $from, array $to): void
    {
        $moved = BankPayment::query()->where('workspace_id', $payment->workspace_id)->whereKey($payment->id)->where('state', $from)->whereNull('target_id')->update($to);
        if ($moved === 0) {
            throw new BankPaymentRefused('taken', __('Otra persona acaba de hacer algo con este pago. Mira cómo quedó.'));
        }
        $payment->refresh();
    }
}
