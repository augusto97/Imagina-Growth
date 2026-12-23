<?php

declare(strict_types=1);

namespace App\Domain\Billing\Invoices;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Support\Money\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Facturar el mes en lote desde la consola de la plataforma (0.34.0, revisión de módulos A14, modulos.md M21).
 *
 * La regla es la de la factura sugerida (`InvoiceSuggestion`): el precio del plan por cada negocio abierto (los cerrados
 * no se facturan) o el del plan de agencia, solo de las cuentas activas o en gracia. Las de prueba y las suspendidas no
 * pagan; las que no tienen plan, tienen un plan gratis o ya pagaron el año (y no deben nada más) no generan factura.
 *
 * Es idempotente por mes: una cuenta que ya tiene una factura de ese periodo que no está anulada (hecha a mano o por
 * un lote anterior) se salta, y dos lotes del mismo mes a la vez no pasan (candado por periodo). Cada factura queda en
 * la auditoría de su cuenta y el lote deja un registro con lo que hizo.
 */
final class IssueMonthInvoices
{
    public const REASON_INVOICED = 'invoiced';

    public const REASON_TRIAL = 'trial';

    public const REASON_SUSPENDED = 'suspended';

    public const REASON_WITHOUT_PLAN = 'without_plan';

    public const REASON_FREE = 'free';

    /** Una factura anual cubre el mes y no hay nada más que cobrar (0.72.0). */
    public const REASON_ANNUAL = 'annual';

    /** El plan lo cobra una suscripción y no hay nada más que cobrar (0.74.0). */
    public const REASON_SUBSCRIPTION = 'subscription';

    /** Lo que dura una petición como mucho: si se corta, se puede repetir enseguida y sigue con las que faltan. */
    private const LOCK_SECONDS = 70;

    public function __construct(
        private readonly IssueInvoice $issue,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Lo que haría el lote, sin emitir nada: las cuentas a facturar con su total y cuántas se saltan y por qué.
     *
     * @return array{
     *     period: string,
     *     to_invoice: list<array{account: Account, suggestion: InvoiceSuggestion, total: string}>,
     *     skipped: array<string, int>
     * }
     */
    public function plan(string $period): array
    {
        self::assertPeriod($period);
        $skipped = array_fill_keys([self::REASON_INVOICED, self::REASON_TRIAL, self::REASON_SUSPENDED, self::REASON_WITHOUT_PLAN, self::REASON_FREE, self::REASON_ANNUAL, self::REASON_SUBSCRIPTION], 0);
        $invoiced = DB::table('billing_invoices')->where('period', $period.'-01')->where('source', BillingInvoice::MANUAL)->whereNotIn('status', BillingInvoice::CLOSED_UNPAID)
            ->distinct()->pluck('account_id')->flip();
        $status = BillingStatus::overallFor();
        // Conserva la fecha quien no pasó a un plan ni pagó, aunque la prueba ya haya terminado y esté en gracia (0.81.0).
        $trials = DB::table('accounts')->whereNotNull('trial_ends_at')->pluck('id')->flip();

        $rows = [];
        /** @var Collection<int, Account> $accounts */
        $accounts = Account::query()->orderBy('name')->get();
        foreach ($accounts as $account) {
            $billing = $trials->has($account->id) ? BillingStatus::TRIAL : ($status[$account->id] ?? BillingStatus::ACTIVE);
            if ($invoiced->has($account->id)) {
                $skipped[self::REASON_INVOICED]++;

                continue;
            }
            if ($billing === BillingStatus::TRIAL || $billing === BillingStatus::SUSPENDED) {
                $skipped[$billing === BillingStatus::TRIAL ? self::REASON_TRIAL : self::REASON_SUSPENDED]++;

                continue;
            }
            $suggestion = InvoiceSuggestion::for($account, $period);
            if ($suggestion->plan === null) {
                $skipped[self::REASON_WITHOUT_PLAN]++;

                continue;
            }
            $total = $suggestion->total();
            if (Decimal::equals($total, '0')) {
                $skipped[match (true) {
                    $suggestion->subscribed => self::REASON_SUBSCRIPTION,
                    $suggestion->paidUntil !== null => self::REASON_ANNUAL,
                    default => self::REASON_FREE,
                }]++;

                continue;
            }
            $rows[] = ['account' => $account, 'suggestion' => $suggestion, 'total' => $total];
        }

        return ['period' => $period, 'to_invoice' => $rows, 'skipped' => $skipped];
    }

    /**
     * Crea las facturas del mes, en borrador. Con `$send` sus correos salen por la cola (`InvoiceRun`, 0.84.0): el PDF es lo que tarda y
     * con muchas cuentas la petición se cortaba a la mitad. La de una cuenta que falla no frena a las demás.
     *
     * @return array{period: string, created: list<BillingInvoice>, sending: int, failed: list<string>, skipped: array<string, int>}
     *
     * @throws MonthInvoicesBusy si otro lote del mismo mes está corriendo
     */
    public function handle(string $period, User $actor, bool $send = false): array
    {
        self::assertPeriod($period);
        $lock = Cache::lock('igr:billing:invoices-batch:'.$period, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new MonthInvoicesBusy;
        }
        try {
            $plan = $this->plan($period);
            $created = [];
            $failed = [];
            foreach ($plan['to_invoice'] as ['account' => $account, 'suggestion' => $suggestion]) {
                try {
                    $invoice = $this->issue->handle($account, $period, $suggestion->lines, $suggestion->currency, null, null, $actor, $suggestion->months, $suggestion->businesses, pdf: false);
                } catch (Throwable $e) {
                    Log::error('igr.billing.month_invoice_failed', ['account_id' => $account->id, 'period' => $period, 'error' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
                    $failed[] = (string) $account->name;

                    continue;
                }
                $this->audit->handle('platform.invoice_created', $invoice, ['number' => $invoice->number, 'total' => (string) $invoice->total, 'batch' => $period], null, $account->id, $actor->id);
                $created[] = $invoice;
            }
            $this->audit->handle('platform.invoices_batch', null, [
                'period' => $period, 'created' => count($created), 'skipped' => array_sum($plan['skipped']), 'sent' => $send,
            ], null, null, $actor->id);
            if ($send) {
                InvoiceRun::start(array_map(fn (BillingInvoice $i): string => $i->id, $created));
            }

            return ['period' => $period, 'created' => $created, 'sending' => $send ? count($created) : 0, 'failed' => $failed, 'skipped' => $plan['skipped']];
        } finally {
            $lock->release();
        }
    }

    private static function assertPeriod(string $period): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw new InvalidArgumentException('period');
        }
    }
}
