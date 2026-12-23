<?php

declare(strict_types=1);

namespace App\Domain\Billing\Invoices;

use App\Domain\Billing\Gateways\GatewayCharge;
use App\Domain\Billing\Jobs\CloseCheckoutsJob;
use App\Domain\Billing\Mail\InvoiceMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\EvaluateBillingStatus;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Support\Console\KeepGoing;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Throwable;

/**
 * Estados de la factura: draft → sent → paid | overdue → paid; draft|sent|overdue → void; paid → refunded (0.74.0: se
 * devolvió el pago en línea). Lo que se marcó a mano como pagada o anulada se puede deshacer si no entró dinero en línea
 * (0.81.0): vuelve a donde estaba según su envío y su plazo.
 * Pagar o anular una vencida reevalúa el estado de cobro de la cuenta (puede volver a activa).
 */
final class InvoiceLifecycle
{
    /** Con qué pagaron una que se marca a mano. */
    public const METHODS = ['transfer', 'cash', 'card', 'other'];

    public function __construct(
        private readonly InvoicePdf $pdf, private readonly AccountBranding $branding, private readonly EvaluateBillingStatus $status,
    ) {}

    /**
     * Si no sale ningún correo sigue como estaba (0.81.0): antes quedaba «Enviada» sin que nadie la recibiera.
     *
     * @return int correos enviados
     */
    public function send(BillingInvoice $invoice): int
    {
        if (! in_array($invoice->status, ['draft', 'sent', 'overdue'], true)) {
            throw new InvalidArgumentException('status');
        }
        $account = $this->account($invoice);
        $this->pdf->path($invoice, $account);
        $brand = $this->branding->for($account);
        $sent = 0;
        foreach (BillingRecipients::for($account) as $to) {
            try {
                Mail::to($to)->send(new InvoiceMail($invoice, $account->name, $brand, AccountBranding::panelUrl($account)));
                $sent++;
            } catch (Throwable $e) {
                Log::warning('igr.billing.invoice_mail_failed', ['invoice' => $invoice->id, 'error' => class_basename($e)]);
            }
        }
        if ($sent > 0) {
            $this->markSent($invoice);
        }

        return $sent;
    }

    /** Queda enviada (se puede pagar desde el panel) aunque el correo no haya salido: las que emite sola la suscripción. */
    public function markSent(BillingInvoice $invoice): void
    {
        $invoice->forceFill(['status' => $invoice->status === 'draft' ? 'sent' : $invoice->status, 'sent_at' => now()])->save();
    }

    /**
     * @param  User|null  $by  quien la marcó a mano; null: la cobró una pasarela
     * @param  string|null  $method  con qué pagaron (`METHODS`)
     */
    public function markPaid(BillingInvoice $invoice, ?CarbonImmutable $paidAt = null, ?User $by = null, ?string $method = null): void
    {
        if (! in_array($invoice->status, ['draft', 'sent', 'overdue'], true)) {
            throw new InvalidArgumentException('status');
        }
        $invoice->forceFill(['status' => 'paid', 'paid_at' => $paidAt ?? now(), 'paid_method' => $method] + self::settledBy($by))->save();
        CloseCheckoutsJob::for($invoice);
        // Pagó: la prueba con fecha termina. Las de antes, sin fecha, siguen como estaban.
        if (DB::table('accounts')->where('id', $invoice->account_id)->whereNotNull('trial_ends_at')->exists()) {
            BillingStatus::endTrial($invoice->account_id);
        }
        $this->status->handle($this->account($invoice), settled: true);
    }

    public function void(BillingInvoice $invoice, ?User $by = null): void
    {
        if (in_array($invoice->status, ['paid', 'void', 'refunded'], true)) {
            throw new InvalidArgumentException('status');
        }
        $invoice->forceFill(['status' => 'void'] + self::settledBy($by))->save();
        CloseCheckoutsJob::for($invoice);
        $this->status->handle($this->account($invoice), settled: true);
    }

    /**
     * Las de esta lista que se pueden deshacer: marcadas a mano, sin dinero que haya entrado en línea (aunque después se
     * devolviera) y que no sean de un cobro automático, porque a la pasarela ya se le dijo que no lo cobre.
     *
     * @param  Collection<int, BillingInvoice>  $invoices
     * @return list<string>
     */
    public static function undoable(Collection $invoices): array
    {
        $ids = $invoices->filter(fn (BillingInvoice $i) => in_array($i->status, ['paid', 'void'], true) && $i->settled_by !== null && $i->source !== BillingInvoice::SUBSCRIPTION)
            ->map(fn (BillingInvoice $i) => $i->id)->values();
        $online = $ids->isEmpty() ? [] : BillingPayment::query()->whereIn('invoice_id', $ids)->whereIn('status', [GatewayCharge::APPROVED, GatewayCharge::REVERSED])->pluck('invoice_id')->all();

        return array_values(array_diff($ids->all(), $online));
    }

    /** «Deshacer» una marcada a mano por error (0.81.0). */
    public function undo(BillingInvoice $invoice): void
    {
        if (self::undoable(new Collection([$invoice])) === []) {
            throw new InvalidArgumentException('status');
        }
        // Al anularla se pudo emitir otra del mismo mes: revivirla cobraría dos veces.
        if ($invoice->status === 'void' && $invoice->source === BillingInvoice::MANUAL && BillingInvoice::query()->where('account_id', $invoice->account_id)->whereKeyNot($invoice->id)
            ->where('source', BillingInvoice::MANUAL)->where('period', $invoice->period->toDateString())->whereNotIn('status', BillingInvoice::CLOSED_UNPAID)
            ->where('created_at', '>', $invoice->settled_at)->exists()) {
            throw new InvalidArgumentException('replaced');
        }
        $invoice->forceFill([
            'status' => match (true) {
                $invoice->sent_at === null => 'draft',
                $invoice->due_at !== null && $invoice->due_at->isPast() => 'overdue',
                default => 'sent',
            },
            'paid_at' => null, 'paid_method' => null, 'settled_by' => null, 'settled_at' => null,
        ])->save();
        $this->status->handle($this->account($invoice));
    }

    /** @return array{settled_by: string|null, settled_at: CarbonInterface|null} */
    private static function settledBy(?User $by): array
    {
        return ['settled_by' => $by?->id, 'settled_at' => $by !== null ? now() : null];
    }

    /** El pago se devolvió: deja de estar pagada y ya no cubre su periodo. */
    public function refund(BillingInvoice $invoice): void
    {
        if ($invoice->status !== 'paid') {
            throw new InvalidArgumentException('status');
        }
        $invoice->forceFill(['status' => 'refunded'])->save();
        $this->status->handle($this->account($invoice));
    }

    /**
     * Pasa a vencidas las enviadas cuyo plazo terminó y reevalúa esas cuentas.
     *
     * @return int facturas vencidas
     */
    public function markOverdue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $invoices = BillingInvoice::query()->where('status', 'sent')->whereNotNull('due_at')->where('due_at', '<', $now)->get();
        // Una que falla no detiene las demás (0.84.0): `igr:billing:status` revisa otra vez toda cuenta con una factura vencida.
        KeepGoing::each('billing.status', $invoices, fn (BillingInvoice $invoice) => $invoice->forceFill(['status' => 'overdue'])->save(), fn (BillingInvoice $invoice): array => ['invoice' => $invoice->id]);
        KeepGoing::each('billing.status', $invoices->pluck('account_id')->unique(), function (string $accountId) use ($now): void {
            $account = Account::query()->whereKey($accountId)->first();
            if ($account !== null) {
                $this->status->handle($account, $now);
            }
        }, fn (string $accountId): array => ['account' => $accountId]);

        return $invoices->count();
    }

    private function account(BillingInvoice $invoice): Account
    {
        return Account::query()->findOrFail($invoice->account_id);
    }
}
