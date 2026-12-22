<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Workspaces\Models\Workspace;

/** Las direcciones de los cobros de la plataforma (0.74.0). */
final class BillingUrls
{
    /** A dónde avisan Mercado Pago y PayPal. Una por pasarela, para toda la instalación. */
    public static function webhook(string $provider): string
    {
        return self::base().'/webhooks/cobros/'.$provider;
    }

    /** La página pública para pagar una factura: quien tiene el enlace la ve y la paga, sin entrar al panel. */
    public static function invoice(BillingInvoice $invoice): string
    {
        return self::base().'/pagar/'.$invoice->publicId().'/'.self::signature($invoice);
    }

    public static function signature(BillingInvoice $invoice): string
    {
        return substr(hash_hmac('sha256', 'billing-invoice|'.$invoice->id, (string) config('app.key')), 0, 32);
    }

    /** «Plan y facturación», a donde vuelve la persona después de autorizar la suscripción. */
    public static function panel(?Workspace $workspace, string $query = ''): string
    {
        return self::base().($workspace !== null ? '/w/'.$workspace->publicId().'/facturacion' : '').($query !== '' ? '?'.$query : '');
    }

    private static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
