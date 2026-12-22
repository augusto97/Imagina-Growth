<?php

declare(strict_types=1);

namespace App\Domain\Billing\Payments;

use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Mail\PaymentReviewMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Lo que tiene que mirar una persona de la plataforma (0.74.0): un pago repetido, uno que no cuadra, uno que llegó después
 * de cancelar o una devolución. La plataforma nunca devuelve plata sola: queda en «Por revisar» y llega un correo.
 */
final class PaymentReviews
{
    /** La factura ya estaba pagada. */
    public const DUPLICATE = 'duplicate';

    /** Sobró dinero después de pagar lo que había. */
    public const UNAPPLIED = 'unapplied';

    /** La suscripción ya se había terminado. */
    public const AFTER_CANCEL = 'after_cancel';

    /** El valor o la moneda no son los de la factura. */
    public const MISMATCH = 'mismatch';

    /** Se devolvió, o el banco abrió una disputa. */
    public const REVERSED = 'reversed';

    public function __construct(private readonly InvoiceLifecycle $invoices, private readonly RecordAuditLog $audit) {}

    public function flag(BillingPayment $payment, string $reason): void
    {
        $payment->forceFill(['review' => $reason, 'reviewed_at' => null])->save();
        $this->audit->handle('billing.payment_review', $payment, ['reason' => $reason, 'provider' => $payment->provider, 'amount' => $payment->currency.' '.$payment->amount], null, $payment->account_id);
        DB::afterCommit(fn () => $this->tell($payment, $reason));
    }

    private function tell(BillingPayment $payment, string $reason): void
    {
        $account = Account::query()->find($payment->account_id);
        $invoice = $payment->invoice_id !== null ? BillingInvoice::query()->find($payment->invoice_id) : null;
        foreach (BillingRecipients::platform() as $to) {
            try {
                Mail::to($to)->send(new PaymentReviewMail(
                    $account !== null ? $account->name : '', $reason, BillingGateways::label($payment->provider), (string) $payment->amount, $payment->currency,
                    $payment->payment_id ?? $payment->external_id, $invoice?->number,
                ));
            } catch (Throwable $e) {
                Log::warning('igr.billing.review_mail_failed', ['payment' => $payment->id, 'error' => class_basename($e)]);
            }
        }
    }

    /** Un pago aprobado se devolvió: la factura que pagó ya no está pagada. */
    public function reversed(BillingPayment $payment): void
    {
        $invoice = $payment->invoice_id !== null ? BillingInvoice::query()->find($payment->invoice_id) : null;
        // Un pago repetido que se devolvió no toca la factura: la pagó el otro.
        if ($invoice !== null && $invoice->status === 'paid' && $payment->review !== self::DUPLICATE) {
            $this->invoices->refund($invoice);
        }
        if ($payment->review === self::DUPLICATE) {
            $payment->forceFill(['reviewed_at' => now()])->save();

            return;
        }
        $this->flag($payment, self::REVERSED);
    }
}
