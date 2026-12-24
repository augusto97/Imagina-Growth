<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Public;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Quotes\Support\QuotePage as QuoteHost;
use App\Domain\SalesQuotes\Http\Panel\QuotePaperController;
use App\Domain\SalesQuotes\Paper\QuotePaper;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Support\Net\PublicLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Descargar en PDF» desde la página del cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3). Lo protege el mismo enlace firmado. Si ya no la puede ver
 * (la retiraron, borraron sus datos o la clave no es), vuelve a la página, que se lo explica.
 */
final class QuotePdfController
{
    /** Armar el papel cuesta más que mostrar la página: por minuto y por conexión. */
    private const PER_MINUTE = 10;

    public function __invoke(Request $request, string $publicKey, string $token, PublicBooking $public): Response
    {
        $ws = $public->resolve($publicKey)[0] ?? null;
        $page = new RedirectResponse('/p/'.rawurlencode($publicKey).'/cotizacion/'.$token, 303);
        if ($ws === null || ! QuoteHost::hostAllows($request, $ws)) {
            return $page;
        }
        if ($public->limited($request, 'sales-quote-pdf', self::PER_MINUTE)) {
            return response(PublicLimit::message(), 429)->withHeaders(['Retry-After' => '60', 'Cache-Control' => 'no-store, private', 'Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return PublicBooking::run($ws, function () use ($ws, $token, $page): Response {
            $quote = QuoteLink::find($ws, $token);

            return $quote === null || $quote->status === 'cancelled' ? $page : QuotePaperController::download($quote, QuotePaper::pdf($ws, $quote));
        });
    }
}
