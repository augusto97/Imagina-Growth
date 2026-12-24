<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\SalesQuotes\Models\SalesQuote;

/** Dónde se abre una cotización en el panel (Embudo → Cotizaciones), sin `/w/ws_…/`: los avisos y «Cobros» llevan ahí. */
final class QuotePath
{
    public static function panel(SalesQuote $quote): string
    {
        return self::of($quote->publicId());
    }

    /** Lo mismo con su ID público (0.93.0: lo que lleva un recorrido). */
    public static function of(string $publicId): string
    {
        return 'leads?tab=cotizaciones&cotizacion='.$publicId;
    }
}
