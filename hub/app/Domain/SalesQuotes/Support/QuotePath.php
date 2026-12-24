<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\SalesQuotes\Models\SalesQuote;

/** Dónde se abre una cotización en el panel (Embudo → Cotizaciones), sin `/w/ws_…/`: los avisos y «Cobros» llevan ahí. */
final class QuotePath
{
    public static function panel(SalesQuote $quote): string
    {
        return 'leads?tab=cotizaciones&cotizacion='.$quote->publicId();
    }
}
