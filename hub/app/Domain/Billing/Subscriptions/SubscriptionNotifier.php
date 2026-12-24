<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Invoices\AccountBranding;
use App\Domain\Billing\Invoices\InvoicePdf;
use App\Domain\Billing\Mail\PaymentReceivedMail;
use App\Domain\Billing\Mail\SubscriptionMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Workspaces\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Los correos de los cobros en línea (0.74.0): el recibo, el cobro automático que empieza o termina, el que no pasó y el que está
 * por pasar (0.87.0). Salen cuando lo que cuentan ya quedó guardado.
 */
final class SubscriptionNotifier
{
    public function __construct(private readonly AccountBranding $branding, private readonly InvoicePdf $pdf) {}

    public function activated(BillingSubscription $subscription): void
    {
        $this->subscription($subscription, SubscriptionMail::ACTIVATED);
    }

    public function ended(BillingSubscription $subscription): void
    {
        $this->subscription($subscription, SubscriptionMail::ENDED);
    }

    /** @param string|null $why por qué lo rechazó el banco */
    public function chargeFailed(BillingSubscription $subscription, BillingInvoice $invoice, ?string $why = null): void
    {
        $this->subscription($subscription, SubscriptionMail::FAILED, $invoice, $why);
    }

    /** El cobro que viene. @return bool si le salió a alguien */
    public function upcoming(BillingSubscription $subscription, CarbonImmutable $at): bool
    {
        $account = Account::query()->find($subscription->account_id);

        return $account !== null && $this->send($account, new SubscriptionMail(
            SubscriptionMail::UPCOMING, $subscription, $account->name, BillingGateways::label($subscription->provider), $this->branding->for($account), AccountBranding::panelUrl($account), at: $at,
        ));
    }

    /** El recibo, con la factura en PDF que ya dice «Pagada». */
    public function paid(BillingInvoice $invoice, BillingPayment $payment, ?BillingSubscription $subscription): void
    {
        $account = Account::query()->find($invoice->account_id);
        if ($account === null) {
            return;
        }
        DB::afterCommit(fn () => $this->receipt($account, $invoice, $payment, $subscription));
    }

    private function receipt(Account $account, BillingInvoice $invoice, BillingPayment $payment, ?BillingSubscription $subscription): void
    {
        try {
            $this->pdf->render($invoice, $account);
        } catch (Throwable $e) {
            Log::warning('igr.billing.receipt_pdf_failed', ['invoice' => $invoice->id, 'error' => class_basename($e)]);
        }
        $this->send($account, new PaymentReceivedMail(
            $invoice->refresh(), $account->name, $this->branding->for($account), AccountBranding::panelUrl($account), BillingGateways::label($payment->provider),
            $subscription?->live() ? $subscription->next_charge_at?->toImmutable() : null,
        ));
    }

    private function subscription(BillingSubscription $subscription, string $kind, ?BillingInvoice $invoice = null, ?string $why = null): void
    {
        $account = Account::query()->find($subscription->account_id);
        if ($account === null) {
            return;
        }
        DB::afterCommit(fn () => $this->send($account, new SubscriptionMail(
            $kind, $subscription, $account->name, BillingGateways::label($subscription->provider), $this->branding->for($account), AccountBranding::panelUrl($account),
            $invoice, $invoice !== null ? BillingUrls::invoice($invoice) : null, $why,
        )));
    }

    private function send(Account $account, Mailable $mail): bool
    {
        $sent = false;
        foreach (BillingRecipients::for($account) as $to) {
            try {
                Mail::to($to)->send(clone $mail);
                $sent = true;
            } catch (Throwable $e) {
                Log::warning('igr.billing.subscription_mail_failed', ['account' => $account->id, 'mail' => class_basename($mail), 'error' => class_basename($e)]);
            }
        }

        return $sent;
    }
}
