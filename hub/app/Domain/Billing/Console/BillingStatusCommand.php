<?php

declare(strict_types=1);

namespace App\Domain\Billing\Console;

use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\EvaluateBillingStatus;
use App\Domain\Billing\Usage\TrialNotices;
use App\Domain\Workspaces\Models\Account;
use App\Support\Console\KeepGoing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cada hora: facturas vencidas, fin de los periodos de gracia (gracia → suspendida), fin de las pruebas con sus avisos y
 * fin de lo que se puso a mano hasta una fecha (0.81.0).
 */
final class BillingStatusCommand extends Command
{
    private const TASK = 'billing.status';

    protected $signature = 'igr:billing:status';

    protected $description = 'Marca las facturas vencidas y revisa el estado de cobro de las cuentas';

    public function handle(InvoiceLifecycle $invoices, EvaluateBillingStatus $status, TrialNotices $trials): int
    {
        // Una cuenta con un dato dañado no deja sin revisar a las demás (0.84.0); se vuelve a mirar en la siguiente vuelta.
        $overdue = 0;
        KeepGoing::run(self::TASK, function () use ($invoices, &$overdue): void {
            $overdue = $invoices->markOverdue();
        });
        KeepGoing::run(self::TASK, fn () => $trials->handle());
        $accounts = Account::query()->where(fn ($q) => $q->whereIn('billing_status', [BillingStatus::GRACE, BillingStatus::SUSPENDED])
            ->orWhere('trial_ends_at', '<=', now())->orWhere('billing_manual_until', '<=', now())
            ->orWhereIn('id', DB::table('billing_invoices')->where('status', 'overdue')->select('account_id'))
            ->orWhereIn('id', DB::table('workspaces')->whereNotNull('usage_status')->select('account_id')))->get();
        KeepGoing::each(self::TASK, $accounts, fn (Account $account) => $status->handle($account), fn (Account $account): array => ['account' => $account->id]);
        $this->info(__(':overdue facturas vencidas; :accounts cuentas revisadas.', ['overdue' => $overdue, 'accounts' => $accounts->count()]));

        return self::SUCCESS;
    }
}
