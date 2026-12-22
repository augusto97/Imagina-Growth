<?php

declare(strict_types=1);

namespace App\Domain\Billing\Jobs;

use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\MercadoPagoBilling;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Cierra los enlaces de pago que quedaron abiertos de una factura que ya se pagó, se anuló o tiene uno más nuevo (0.74.1). En
 * Mercado Pago un enlace abierto se puede volver a pagar; una orden de PayPal no cobra sin que el hub la capture. Si no se
 * puede cerrar, vence solo a los tres días.
 */
final class CloseCheckoutsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(public readonly string $invoiceId, public readonly ?string $exceptId = null) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [20, 120, 600];
    }

    /** Lo deja en la cola si hay algo que cerrar. */
    public static function for(BillingInvoice $invoice, ?BillingPayment $except = null): void
    {
        if (self::open($invoice->id, $except?->id)->exists()) {
            self::dispatch($invoice->id, $except?->id)->onQueue('default')->afterCommit();
        }
    }

    public function handle(BillingGateways $gateways): void
    {
        $gateway = $gateways->get(BillingGateway::MERCADOPAGO);
        if (! $gateway->configured()) {
            return;
        }
        foreach (self::open($this->invoiceId, $this->exceptId)->get() as $checkout) {
            $gateway->closeCheckout($checkout->external_id);
            $checkout->forceFill(['status' => 'abandoned'])->save();
        }
    }

    /** @return Builder<BillingPayment> */
    private static function open(string $invoiceId, ?string $exceptId): Builder
    {
        return BillingPayment::query()->where('invoice_id', $invoiceId)->where('provider', BillingGateway::MERCADOPAGO)->where('kind', BillingPayment::CHECKOUT)
            ->where('status', 'started')->where('created_at', '>=', now()->subDays(MercadoPagoBilling::CHECKOUT_DAYS))
            ->when($exceptId !== null, fn (Builder $q) => $q->whereKeyNot($exceptId));
    }
}
