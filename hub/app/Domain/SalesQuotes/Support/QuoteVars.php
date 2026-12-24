<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Los datos `cotizacion.*` de una mandada por el chat (0.92.0), para la plantilla «Tu cotización está lista» y las automatizaciones. Son los
 * de hoy: si le cambiaron el valor o le dieron más tiempo, el mensaje dice lo nuevo. Ninguno queda vacío ni con saltos de línea, que
 * WhatsApp no acepta en una plantilla.
 */
final class QuoteVars
{
    /** @return array{servicio: string, valor: string, moneda: string, numero: string, enlace: string, vence: string} */
    public static function of(Workspace $ws, SalesQuote $quote): array
    {
        $tz = $ws->timezone ?: 'America/Bogota';
        $until = PublicBooking::es(CarbonImmutable::instance($quote->expires_at ?? CarbonImmutable::now()->addDays($quote->valid_days ?? QuoteSettings::VALID_DAYS))->setTimezone($tz));

        return [
            'servicio' => trim((string) preg_replace('/\s+/u', ' ', QuoteTexts::name($quote))),
            'valor' => $quote->total,
            'moneda' => $quote->currency,
            'numero' => (string) ($quote->number ?? QuoteSettings::for($ws)['first_number']),
            'enlace' => QuoteLink::url($ws, $quote),
            'vence' => $until->isoFormat($until->year === CarbonImmutable::now($tz)->year ? 'D [de] MMMM' : 'D [de] MMMM [de] YYYY'),
        ];
    }
}
