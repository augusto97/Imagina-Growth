<?php

declare(strict_types=1);

namespace App\Domain\Billing\Payments;

use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;

/**
 * Dónde se paga una factura (0.74.0): la página con Mercado Pago y PayPal si alguno cobra en su moneda; si no, el enlace de
 * pago propio de Plataforma → Ajustes → Facturación, si hay.
 */
final class InvoiceLink
{
    public function __construct(private readonly BillingGateways $gateways) {}

    public function for(BillingInvoice $invoice): ?string
    {
        if (! in_array($invoice->status, ['draft', ...BillingInvoice::OPEN], true) || (float) $invoice->total <= 0) {
            return null;
        }

        return $this->gateways->forCurrency($invoice->currency) !== [] ? BillingUrls::invoice($invoice) : $invoice->payment_url;
    }

    /** ¿La pasarela va a volver a cobrar sola esta factura? Entonces no se paga por fuera: se pagaría dos veces. */
    public static function retrying(BillingInvoice $invoice): bool
    {
        return $invoice->source === BillingInvoice::SUBSCRIPTION && $invoice->subscription_id !== null && in_array($invoice->status, BillingInvoice::OPEN, true)
            && BillingSubscription::query()->live()->where('retrying', true)->whereKey($invoice->subscription_id)->exists();
    }
}
