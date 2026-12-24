<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuotePage;
use App\Domain\Workspaces\Models\Workspace;

/** La página del cliente para el equipo, sin botones que hagan algo (0.92.0): la misma que él abre (`QuotePage::preview`), en el idioma del negocio. */
final class QuotePreview
{
    public static function html(Workspace $ws, SalesQuote $quote): string
    {
        return PublicBooking::run($ws, fn (): string => (string) app(QuotePage::class)->preview($ws, $quote)->getContent());
    }
}
