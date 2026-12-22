<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Invoices\InvoiceSuggestion;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Workspaces\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Hasta cuándo ya está cobrado el plan de una cuenta (0.74.0): con eso se sabe cuándo empieza a cobrar una suscripción
 * nueva para que nadie pague dos veces el mismo mes. Una factura del mes que todavía no se paga también cuenta: ese mes se
 * paga con ella.
 */
final class PaidPeriod
{
    /** @return array{until: CarbonImmutable, by: string}|null null: no hay nada cobrado, la suscripción empieza ya */
    public static function for(Account $account, ?CarbonImmutable $now = null): ?array
    {
        $now ??= CarbonImmutable::now();
        $live = BillingSubscription::liveFor($account->id);
        if ($live?->status === BillingSubscription::PAST_DUE) {
            // El último cobro falló: la suscripción nueva cobra ya y reemplaza la factura que quedó pendiente.
            return null;
        }
        $until = $live?->paidThrough()?->toImmutable();
        if ($until !== null && $until->greaterThan($now)) {
            return ['until' => $until, 'by' => 'subscription'];
        }
        // Una que se canceló pero todavía tiene días pagados.
        $ended = BillingSubscription::query()->where('account_id', $account->id)->where('status', BillingSubscription::CANCELLED)
            ->whereNotNull('activated_at')->where('ends_at', '>', $now)->max('ends_at');
        if ($live === null && $ended !== null) {
            return ['until' => CarbonImmutable::parse((string) $ended), 'by' => 'subscription'];
        }
        $month = $now->format('Y-m');
        $annual = InvoiceSuggestion::coverage($account->id, $month);
        $invoiced = $annual !== null || BillingInvoice::query()->where('account_id', $account->id)->where('source', BillingInvoice::MANUAL)
            ->whereNotIn('status', BillingInvoice::CLOSED_UNPAID)->where('period', $month.'-01')->whereNotNull('businesses')->exists();
        if ($invoiced) {
            // El día 1 a mediodía UTC: en las Américas ya es ese día y no el último del mes anterior.
            $end = CarbonImmutable::parse(($annual['until'] ?? $month).'-01 12:00:00', 'UTC')->addMonthNoOverflow();

            return ['until' => $end, 'by' => 'invoice'];
        }
        $trial = DB::table('accounts')->where('id', $account->id)->where('billing_status', BillingStatus::TRIAL)->value('trial_ends_at');
        if ($trial !== null && CarbonImmutable::parse((string) $trial)->greaterThan($now)) {
            return ['until' => CarbonImmutable::parse((string) $trial), 'by' => 'trial'];
        }

        return null;
    }
}
