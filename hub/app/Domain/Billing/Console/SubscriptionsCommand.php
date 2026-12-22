<?php

declare(strict_types=1);

namespace App\Domain\Billing\Console;

use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Payments\InvoicePayments;
use App\Domain\Billing\Subscriptions\EndSubscription;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * La revisión de los cobros en línea (0.74.0), cada hora. Con esto funciona aunque un aviso de la pasarela no llegue:
 *
 * - las suscripciones a las que les toca cobro, con un cobro fallido o que no se miran hace un día;
 * - las que nadie autorizó (a los 3 días dejan de esperarse) y las que la pasarela todavía no confirmó como canceladas;
 * - los planes que empiezan a regir o terminan hoy;
 * - los pagos sueltos en proceso;
 * - los negocios cerrados: a una cuenta sin negocios abiertos no se le cobra más.
 */
final class SubscriptionsCommand extends Command
{
    protected $signature = 'igr:billing:subscriptions';

    protected $description = 'Revisa las suscripciones y los pagos en línea de los planes con Mercado Pago y PayPal';

    public function handle(BillingGateways $gateways, SyncSubscription $sync, EndSubscription $end, InvoicePayments $payments): int
    {
        $this->plans($sync, $end);
        $providers = array_map(fn ($gateway) => $gateway->name(), $gateways->configured());
        $synced = 0;
        if ($providers !== []) {
            $this->closed($end);
            $synced = $this->sync($providers, $sync, $end);
            $this->payments($providers, $payments);
        }
        $this->info(__(':n suscripciones revisadas.', ['n' => $synced]));

        return self::SUCCESS;
    }

    private function plans(SyncSubscription $sync, EndSubscription $end): void
    {
        BillingSubscription::query()->live()->whereNull('applied_at')->where('apply_at', '<=', now())->get()
            ->each(fn (BillingSubscription $s) => $this->guard($s, fn () => $sync->apply($s)));
        BillingSubscription::query()->where('status', BillingSubscription::CANCELLED)->where('cancel_mode', BillingSubscription::END_PLAN)
            ->whereNull('plan_ended_at')->where('ends_at', '<=', now())->get()
            ->each(fn (BillingSubscription $s) => $this->guard($s, fn () => $end->endPlan($s)));
    }

    private function closed(EndSubscription $end): void
    {
        BillingSubscription::query()->live()->get()->each(function (BillingSubscription $s) use ($end): void {
            $open = DB::table('workspaces')->where('account_id', $s->account_id)->where('status', '!=', WorkspaceClosure::STATUS)->exists();
            if (! $open) {
                $this->guard($s, fn () => $end->system($s, 'closed'));
            }
        });
    }

    /** @param list<string> $providers */
    private function sync(array $providers, SyncSubscription $sync, EndSubscription $end): int
    {
        $due = BillingSubscription::query()->whereIn('provider', $providers)->whereNotNull('external_id')->where(function ($q): void {
            $q->where('status', BillingSubscription::PENDING)
                ->orWhere(fn ($live) => $live->live()->where(fn ($w) => $w->where('status', BillingSubscription::PAST_DUE)
                    ->orWhereNull('last_charge_at')->orWhereNull('next_charge_at')->orWhere('next_charge_at', '<=', now())
                    ->orWhereNull('last_synced_at')->orWhere('last_synced_at', '<=', now()->subDay())))
                // Terminadas que la pasarela todavía no confirma, y las recientes: una que autorizan tarde se cancela sola.
                ->orWhere(fn ($ended) => $ended->whereIn('status', [BillingSubscription::CANCELLED, BillingSubscription::EXPIRED])->whereNull('provider_ended_at'));
        })->orderBy('last_synced_at')->limit(500)->get();
        foreach ($due as $subscription) {
            $this->guard($subscription, function () use ($subscription, $sync, $end): void {
                $sync->handle($subscription);
                if ($subscription->status === BillingSubscription::PENDING && $subscription->created_at?->lt(now()->subDays((int) config('igr-plans.subscriptions.pending_days', 3)))) {
                    $end->expire($subscription);
                }
            });
        }

        return $due->count();
    }

    /** @param list<string> $providers */
    private function payments(array $providers, InvoicePayments $payments): void
    {
        $rows = BillingPayment::query()->whereIn('provider', $providers)->whereNotNull('invoice_id')->where(function ($q): void {
            $q->where(fn ($w) => $w->where('kind', BillingPayment::CHECKOUT)->where('status', 'started')->where('created_at', '>=', now()->subDays(2)))
                ->orWhere(fn ($w) => $w->where('status', 'pending')->where('kind', '!=', BillingPayment::CHARGE)
                    ->where('created_at', '>=', now()->subDays((int) config('igr-plans.subscriptions.payment_check_days', 15))));
        })->limit(500)->get();
        foreach ($rows->unique('invoice_id') as $row) {
            $invoice = BillingInvoice::query()->find($row->invoice_id);
            if ($invoice !== null) {
                $this->guard($row, fn () => $payments->refresh($invoice));
            }
        }
        BillingPayment::query()->where('kind', BillingPayment::CHECKOUT)->where('status', 'started')->where('created_at', '<', now()->subDays(2))->update(['status' => 'abandoned']);
    }

    /** Una que falla no detiene las demás. */
    private function guard(BillingSubscription|BillingPayment $row, callable $do): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            Log::warning('igr.billing.subscriptions_check_failed', ['id' => $row->id, 'provider' => $row->provider, 'error' => class_basename($e)]);
        }
    }
}
