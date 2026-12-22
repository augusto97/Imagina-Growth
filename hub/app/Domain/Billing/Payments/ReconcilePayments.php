<?php

declare(strict_types=1);

namespace App\Domain\Billing\Payments;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * La revisión de la cuenta de la pasarela, dos veces al día (0.74.1): encuentra lo que cambió aunque su aviso no llegue. Una
 * devolución o un contracargo de hace meses, y un pago que entró por un enlace que ya no se estaba mirando.
 *
 * En Mercado Pago se leen los pagos que cambiaron desde la última revisión buena, con un día de más por si algo se cruzó. En
 * PayPal, que no los busca por fecha, se vuelven a mirar los pagos sueltos de los últimos meses.
 */
final class ReconcilePayments
{
    private const EVERY_HOURS = 12;

    /** Los pagos sueltos de PayPal que se vuelven a mirar. */
    private const PAYPAL_DAYS = 90;

    private const PAYPAL_LIMIT = 300;

    public function __construct(private readonly RoutePayment $route, private readonly InvoicePayments $payments) {}

    /**
     * @return int|null cuántos pagos miró (null: todavía no le toca)
     *
     * @throws BillingGatewayException
     */
    public function handle(BillingGateway $gateway): ?int
    {
        $key = 'igr:billing:reconciled:'.$gateway->name();
        $last = Cache::get($key);
        $now = CarbonImmutable::now();
        if (is_int($last) && $last > $now->subHours(self::EVERY_HOURS)->getTimestamp()) {
            return null;
        }
        $since = is_int($last) ? CarbonImmutable::createFromTimestamp($last)->subDay() : $now->subDays((int) config('igr-plans.subscriptions.payment_check_days', 15));
        $seen = 0;
        $failed = 0;
        foreach ($gateway->changedPayments($since) as $payment) {
            $seen++;
            $failed += $this->try($gateway, $payment->id, fn () => $this->route->handle($gateway, $payment));
        }
        if ($gateway->name() === BillingGateway::PAYPAL) {
            foreach ($this->orders() as $order) {
                $seen++;
                $failed += $this->try($gateway, $order->id, function () use ($order): void {
                    $invoice = BillingInvoice::query()->find($order->invoice_id);
                    if ($invoice !== null) {
                        $this->payments->refreshOne($invoice, $order);
                    }
                });
            }
        }
        // Si alguno falló, la próxima hora se mira otra vez desde el mismo punto.
        if ($failed === 0) {
            Cache::forever($key, $now->getTimestamp());
        }

        return $seen;
    }

    /** @return iterable<BillingPayment> */
    private function orders(): iterable
    {
        return BillingPayment::query()->where('provider', BillingGateway::PAYPAL)->where('kind', BillingPayment::CHECKOUT)->where('status', 'approved')
            ->where('paid_at', '>=', now()->subDays(self::PAYPAL_DAYS))->latest('paid_at')->limit(self::PAYPAL_LIMIT)->get();
    }

    /** Uno que falla no detiene los demás. Si la pasarela no responde, no se sigue. */
    private function try(BillingGateway $gateway, string $id, callable $do): int
    {
        try {
            $do();

            return 0;
        } catch (BillingGatewayException $e) {
            if ($e->reason !== 'rejected') {
                throw $e;
            }
            $error = $e->reason;
        } catch (Throwable $e) {
            $error = class_basename($e);
        }
        Log::warning('igr.billing.reconcile_payment_failed', ['provider' => $gateway->name(), 'payment' => $id, 'error' => $error]);

        return 1;
    }
}
