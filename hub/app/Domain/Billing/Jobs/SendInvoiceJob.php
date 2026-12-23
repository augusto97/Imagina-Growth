<?php

declare(strict_types=1);

namespace App\Domain\Billing\Jobs;

use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\InvoiceRun;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Workspaces\Models\Account;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Throwable;

/**
 * Manda una de las facturas del mes, con su PDF (0.84.0, `InvoiceRun`). Solo si sigue en borrador: la que ya salió, se pagó o se anuló
 * mientras esperaba no se toca. Se intenta tres veces en unos tres minutos: quien facturó está mirando el avance.
 */
final class SendInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    public function __construct(public readonly string $invoiceId)
    {
        $this->onQueue('default');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(InvoiceLifecycle $lifecycle): void
    {
        $invoice = BillingInvoice::query()->find($this->invoiceId);
        $account = $invoice?->status === 'draft' ? Account::query()->find($invoice->account_id) : null;
        if ($invoice === null || $account === null) {
            return;
        }
        if (BillingRecipients::for($account) === []) {
            InvoiceRun::failed($this->invoiceId, InvoiceRun::NO_EMAIL);

            return;
        }
        if ($lifecycle->send($invoice) === 0) {
            throw new RuntimeException('invoice_mail');
        }
    }

    public function failed(?Throwable $e = null): void
    {
        InvoiceRun::failed($this->invoiceId, InvoiceRun::MAIL);
    }
}
