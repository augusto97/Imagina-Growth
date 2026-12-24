<?php

declare(strict_types=1);

namespace App\Domain\Billing\Console;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\MercadoPagoBilling;
use App\Domain\Billing\Gateways\RejectedKeys;
use App\Domain\Billing\Mail\CollectionsAlertMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Payments\InvoicePayments;
use App\Domain\Billing\Payments\ReconcilePayments;
use App\Domain\Billing\Subscriptions\EndSubscription;
use App\Domain\Billing\Subscriptions\MissingCharges;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use App\Domain\Billing\Subscriptions\UpcomingCharges;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * La revisión de los cobros en línea (0.74.0), cada hora. Con esto funciona aunque un aviso de la pasarela no llegue:
 *
 * - las suscripciones a las que les toca cobro, con un cobro fallido o que no se miran hace un día;
 * - las que nadie autorizó (a los 3 días dejan de esperarse) y las que la pasarela todavía no confirmó como canceladas;
 * - los planes que empiezan a regir o terminan hoy;
 * - los pagos sueltos en proceso;
 * - dos veces al día, todo lo que cambió en la cuenta de la pasarela: devoluciones, contracargos y pagos tardíos (0.74.1);
 * - las suscripciones activas sin el cobro que les tocaba, y las llaves que la pasarela dejó de aceptar: se avisa a la
 *   plataforma (0.74.1);
 * - los negocios cerrados: a una cuenta sin negocios abiertos no se le cobra más;
 * - los cobros de los próximos días: se avisan por correo, una vez cada uno (0.87.0).
 */
final class SubscriptionsCommand extends Command
{
    protected $signature = 'igr:billing:subscriptions';

    protected $description = 'Revisa las suscripciones y los pagos en línea de los planes con Mercado Pago y PayPal';

    public function handle(BillingGateways $gateways, SyncSubscription $sync, EndSubscription $end, InvoicePayments $payments, ReconcilePayments $reconcile, MissingCharges $missing, UpcomingCharges $upcoming): int
    {
        $this->plans($sync, $end);
        $providers = array_map(fn ($gateway) => $gateway->name(), $gateways->configured());
        $synced = 0;
        if ($providers !== []) {
            $this->closed($end);
            $synced = $this->sync($providers, $sync, $end);
            $this->payments($providers, $payments);
            $this->reconcile($gateways, $reconcile);
            $this->missing($missing);
            $this->keys($gateways);
        }
        // Al final: la fecha y el estado de cada suscripción acaban de revisarse.
        $upcoming->tell();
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
        // Un día más de lo que sirve el enlace.
        $open = now()->subDays(MercadoPagoBilling::CHECKOUT_DAYS + 1);
        $rows = BillingPayment::query()->whereIn('provider', $providers)->whereNotNull('invoice_id')->where(function ($q) use ($open): void {
            $q->where(fn ($w) => $w->where('kind', BillingPayment::CHECKOUT)->where('status', 'started')->where('created_at', '>=', $open))
                ->orWhere(fn ($w) => $w->where('status', 'pending')->where('kind', '!=', BillingPayment::CHARGE)
                    ->where('created_at', '>=', now()->subDays((int) config('igr-plans.subscriptions.payment_check_days', 15))));
        })->limit(500)->get();
        foreach ($rows->unique('invoice_id') as $row) {
            $invoice = BillingInvoice::query()->find($row->invoice_id);
            if ($invoice !== null) {
                $this->guard($row, fn () => $payments->refresh($invoice));
            }
        }
        BillingPayment::query()->where('kind', BillingPayment::CHECKOUT)->where('status', 'started')->where('created_at', '<', $open)->update(['status' => 'abandoned']);
    }

    private function reconcile(BillingGateways $gateways, ReconcilePayments $reconcile): void
    {
        foreach ($gateways->configured() as $gateway) {
            try {
                $reconcile->handle($gateway);
            } catch (Throwable $e) {
                Log::warning('igr.billing.reconcile_failed', ['provider' => $gateway->name(), 'error' => $e instanceof BillingGatewayException ? $e->reason : class_basename($e)]);
            }
        }
    }

    private function missing(MissingCharges $missing): void
    {
        $new = $missing->mark();
        if ($new->isNotEmpty()) {
            $names = array_values(Account::query()->whereIn('id', $new->pluck('account_id'))->orderBy('name')->limit(50)->get()->map(fn (Account $a) => $a->name)->all());
            $this->tell(new CollectionsAlertMail(CollectionsAlertMail::MISSING, '', $names));
        }
    }

    /** Antes de avisar se pregunta otra vez: un rechazo suelto no quiere decir que las llaves ya no sirvan. */
    private function keys(BillingGateways $gateways): void
    {
        foreach ($gateways->configured() as $gateway) {
            if (! RejectedKeys::is($gateway->name())) {
                continue;
            }
            try {
                $gateway->verify();
            } catch (BillingGatewayException $e) {
                if ($e->reason === 'invalid_keys' && Cache::add('igr:billing:keys-told:'.$gateway->name(), 1, now()->addDay())) {
                    $this->tell(new CollectionsAlertMail(CollectionsAlertMail::KEYS, BillingGateways::label($gateway->name())));
                }
            }
        }
    }

    private function tell(CollectionsAlertMail $mail): void
    {
        foreach (BillingRecipients::platform() as $to) {
            try {
                Mail::to($to)->send(clone $mail);
            } catch (Throwable $e) {
                Log::warning('igr.billing.collections_mail_failed', ['kind' => $mail->kind, 'error' => class_basename($e)]);
            }
        }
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
